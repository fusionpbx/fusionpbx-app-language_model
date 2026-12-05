<?php

/**
 * language_model_openai_compat class
 *
 * Shared chat() implementation for any OpenAI-compatible
 * /v1/chat/completions server (OpenAI, llama.cpp server, vLLM, LM Studio,
 * ...). The language_model_openai, language_model_llama,
 * language_model_unsloth and language_model_inworld engines extend this
 * class: their chat() overrides inject the engine's configured
 * api_url/api_key/api_model (and engine-specific knobs such as the
 * llama.cpp chat-template thinking switch or InWorld's Basic auth) and
 * then delegate here.
 *
 * Divergence path for engines whose server drifts from the others (pick
 * the lowest level that covers the need — do NOT copy this file):
 *   1. inject/adjust $opts in the engine's chat() override (the common case)
 *   2. override one of the protected hooks below (build_payload_messages(),
 *      build_payload_tools(), finish_reply(), chat_stream(), ...)
 *   3. replace chat() entirely in the engine (see language_model_ollama,
 *      which speaks a different protocol and does not extend this class)
 *   4. drop the extends once the engine is no longer OpenAI-compatible
 */
class language_model_openai_compat {

	/**
	 * Reject malformed or non-http(s) endpoint overrides (e.g. file:// or
	 * gopher://). Private hosts are intentionally allowed: a self-hosted
	 * server is normally reached over the local network, and the value
	 * comes from server-side settings, not from end-user input.
	 *
	 * @return string|null an error message, or null when the URL is valid
	 */
	protected function validate_chat_api_url(string $url): ?string {
		$parsed = parse_url($url);
		if (!$parsed || empty($parsed['host'])) {
			return 'invalid api_url';
		}
		if (!in_array(strtolower($parsed['scheme'] ?? ''), ['http', 'https'], true)) {
			return 'api_url must use http or https';
		}
		return null;
	}

	/**
	 * Build the /v1/chat/completions URL from a base URL in any of the
	 * common forms: a trailing /v1 (or /vN) is stripped before
	 * /v1/chat/completions is appended, so http://host:8484,
	 * http://host:8484/v1, and a full .../v1/chat/completions path all
	 * work.
	 */
	protected function build_chat_url(string $api_url): string {
		if (preg_match('#/chat/completions$#', $api_url) === 1) {
			return $api_url;
		}
		return preg_replace('#/v[0-9]+$#i', '', $api_url) . '/v1/chat/completions';
	}

	/**
	 * Serialize a tool call's arguments into the wire form every
	 * OpenAI-compatible server requires: a JSON **object** string.
	 *
	 * llama.cpp renders assistant tool calls through the model's chat
	 * template, and strict templates (Qwen3 and friends) raise
	 * "Tool call arguments for function \"…\" must be an object/mapping or a
	 * JSON string" — and answer with HTTP 500 — for anything that is not an
	 * object. PHP hands json_encode() of an empty array as "[]" (a list, not
	 * a mapping) and a failed encode as false; both fail there and take the
	 * whole request down with them (and every later turn that replays it
	 * from history), so the shape is enforced here once, at the boundary.
	 *
	 * @param mixed $args array, object (the agent uses stdClass for empty
	 *                    arguments), an already-encoded JSON string, or junk.
	 * @return string a JSON object string ('{}' when nothing usable remains)
	 */
	protected function tool_call_arguments_json($args): string {
		if (is_string($args)) {
			//already in wire form: keep an encoded object verbatim so nothing
			//the model produced is re-escaped or lost; normalize everything else
			$text = trim($args);
			if ($text === '') {
				return '{}';
			}
			$decoded = json_decode($text, true);
			if (is_array($decoded) && !array_is_list($decoded)) {
				return $text;
			}
			$args = $decoded; //a list, a scalar or bad JSON: normalize below
		}
		if (is_object($args)) {
			//stdClass and friends always encode as {} or {...}
			$json = json_encode($args);
			return is_string($json) ? $json : '{}';
		}
		if (!is_array($args)) {
			return '{}'; //null / bool / number: no usable arguments
		}
		if ($args === []) {
			return '{}'; //an empty call must never serialize as []
		}
		//a top-level list (some models emit ["…"] instead of an object) keeps
		//its values under positional keys rather than being dropped outright
		$flags = array_is_list($args) ? JSON_FORCE_OBJECT : 0;
		$json = json_encode($args, $flags);
		if (!is_string($json)) {
			//invalid UTF-8 (a byte-truncated file read, binary in a tool
			//result) makes json_encode() fail: replace the bad bytes rather
			//than sending false, which the chat template rejects outright
			$json = json_encode($args, $flags | JSON_INVALID_UTF8_SUBSTITUTE);
		}
		return is_string($json) ? $json : '{}';
	}

	/**
	 * Convert internal messages (role, content, name?, tool_calls?, images?
	 * base64 list) to the OpenAI /v1/chat/completions format:
	 *  - images become content parts (data-URI image_url entries)
	 *  - assistant tool_calls arrive in OpenAI form (agent history) or flat
	 *    Ollama form; both are normalized to {id, type, function}, with
	 *    synthetic ids when a history entry has none
	 *  - role=tool results are linked to their call via tool_call_id (from
	 *    the id when present, else the ids assigned to the preceding
	 *    assistant tool_calls, in order; the name is the last resort)
	 *
	 * @return array
	 */
	protected function build_payload_messages(array $messages): array {
		$out = [];
		$pending_call_ids = []; //assistant tool_call ids waiting for their role=tool result
		$seq = 0;
		foreach ($messages as $m) {
			$role = $m['role'] ?? 'user';
			$content = $m['content'] ?? '';
			if (!is_string($content)) {
				$content = '';
			}
			//JSON must be valid UTF-8: a byte-truncated or binary tool result
			//(a file read cut mid-character, binary command output) makes
			//json_encode() of the whole payload fail and the turn with it, so
			//the bad bytes are replaced here rather than killing the request
			if ($content !== '' && !mb_check_encoding($content, 'UTF-8')) {
				$content = mb_convert_encoding($content, 'UTF-8', 'UTF-8');
			}

			$d = ['role' => $role, 'content' => $content];
			//base64 images → OpenAI content parts
			if ($role === 'user' && !empty($m['images']) && is_array($m['images'])) {
				$parts = [['type' => 'text', 'text' => $content]];
				foreach ($m['images'] as $b64) {
					if (is_string($b64) && $b64 !== '') {
						$parts[] = ['type' => 'image_url', 'image_url' => ['url' => 'data:image/png;base64,' . $b64]];
					}
				}
				$d['content'] = $parts;
			}
			if ($role === 'assistant' && !empty($m['tool_calls']) && is_array($m['tool_calls'])) {
				foreach ($m['tool_calls'] as $tc) {
					if (!is_array($tc)) {
						continue;
					}
					$fn = $tc['function'] ?? null;
					if (is_array($fn) && isset($fn['name'])) {
						//OpenAI form (the agent's history entries)
						$name = (string)$fn['name'];
						$args = $fn['arguments'] ?? [];
						$id = isset($tc['id']) && is_string($tc['id']) && $tc['id'] !== '' ? $tc['id'] : 'call_' . (++$seq);
					} elseif (isset($tc['name'])) {
						//flat Ollama form
						$name = (string)$tc['name'];
						$args = $tc['arguments'] ?? [];
						$id = 'call_' . (++$seq);
					} else {
						continue;
					}
					//arguments must reach the server as a JSON object string —
					//never "[]" and never false (see tool_call_arguments_json)
					$d['tool_calls'][] = [
						'id' => $id,
						'type' => 'function',
						'function' => ['name' => $name, 'arguments' => $this->tool_call_arguments_json($args)],
					];
					$pending_call_ids[] = $id;
				}
				if (empty($d['tool_calls'])) {
					unset($d['tool_calls']);
				}
			}
			if ($role === 'tool') {
				$d['tool_call_id'] = isset($m['id']) && $m['id'] !== '' ? (string)$m['id']
					: (!empty($pending_call_ids) ? array_shift($pending_call_ids) : ((string)($m['name'] ?? 'call_' . $seq)));
			}
			$out[] = $d;
		}
		return $out;
	}

	/**
	 * Normalize tool definitions to the OpenAI 'tools' array
	 * (['type' => 'function', 'function' => [...]]); flat (Ollama-style)
	 * entries are wrapped, anything unrecognized is dropped.
	 *
	 * @return array
	 */
	protected function build_payload_tools(array $tools): array {
		$out = [];
		foreach ($tools as $t) {
			if (!is_array($t)) {
				continue;
			}
			if (isset($t['function']['name'])) {
				$t['type'] = $t['type'] ?? 'function';
				$out[] = $t;
			} elseif (isset($t['name'])) {
				$out[] = [
					'type' => 'function',
					'function' => [
						'name' => $t['name'],
						'description' => $t['description'] ?? '',
						'parameters' => $t['parameters'] ?? ['type' => 'object', 'properties' => new stdClass()],
					],
				];
			}
		}
		return $out;
	}

	/**
	 * Recover a tool name that some models stream without one, by matching
	 * the argument keys against the provided tool schemas (the schema whose
	 * properties cover the most argument keys wins).
	 *
	 * @return string
	 */
	protected function match_tool_name(array $args, ?array $tools): string {
		if (empty($tools) || !is_array($tools)) {
			return '';
		}
		$keys = array_keys($args);
		if ($keys === []) {
			if (count($tools) === 1) {
				$t = $tools[0];
				return (string)($t['function']['name'] ?? $t['name'] ?? '');
			}
			return '';
		}
		$best = '';
		$best_score = 0;
		foreach ($tools as $t) {
			if (!is_array($t)) {
				continue;
			}
			$fn = $t['function'] ?? $t;
			$props = array_keys((array)($fn['parameters']['properties'] ?? []));
			$score = 0;
			foreach ($keys as $k) {
				if (in_array($k, $props, true)) {
					$score++;
				}
			}
			if ($score > $best_score) {
				$best_score = $score;
				$best = (string)($fn['name'] ?? '');
			}
		}
		return $best;
	}

	/**
	 * chat
	 * Multi-message chat against an OpenAI-compatible /v1/chat/completions
	 * endpoint with native tool calling, reasoning (thinking) capture, and
	 * SSE streaming with a throttled progress callback.
	 *
	 * @param string $model    model name ('' → opts['api_model'])
	 * @param array  $messages internal messages (see build_payload_messages)
	 * @param array|null $tools OpenAI 'tools' array (flat entries are
	 *                         normalized) or null
	 * @param array  $opts     ['api_url' => string (required; base URL in
	 *                         any form — see build_chat_url), 'api_key' =>
	 *                         string (Bearer; skipped when empty),
	 *                         'api_model' => string, 'temperature' => float,
	 *                         'timeout' => int, 'auth' => string ('basic'
	 *                         sends the api_key as an HTTP Basic credential
	 *                         — InWorld's base64 "username:password" pair;
	 *                         the default is Bearer), 'num_ctx' => int (sent as
	 *                         llama.cpp options.num_ctx, plus a matching
	 *                         max_tokens; other servers ignore 'options'),
	 *                         'chat_template_kwargs' => array (llama.cpp,
	 *                         e.g. enable_thinking), 'extra' => array
	 *                         (merged into the payload), 'stream' => bool
	 *                         (default true), 'on_progress' => callable]
	 *                         invoked (throttled ~1s, always on done) with
	 *                         ['thinking', 'content', 'completion_tokens',
	 *                         'done']
	 * @return array ['ok', 'content', 'tool_calls' (flat name+arguments),
	 *               'thinking', 'prompt_tokens', 'completion_tokens',
	 *               'eval_duration' (ms), 'total_duration' (ms), 'error']
	 */
	public function chat(string $model, array $messages, ?array $tools = null, array $opts = []): array {

		// Default result so every path returns the same shape
		$result = [
			'ok' => false,
			'content' => '',
			'tool_calls' => [],
			'thinking' => '',
			'prompt_tokens' => 0,
			'completion_tokens' => 0,
			'eval_duration' => 0,
			'total_duration' => 0,
			'error' => '',
		];

		if (empty($messages)) {
			$result['error'] = 'no messages provided';
			return $result;
		}

		// Use the selected model or the configured default
		if ($model === '') {
			$model = (string)($opts['api_model'] ?? '');
		}
		if ($model === '') {
			$result['error'] = 'no model selected';
			return $result;
		}

		$api_url = rtrim((string)($opts['api_url'] ?? ''), '/');
		if ($api_url === '') {
			$result['error'] = 'no api_url configured';
			return $result;
		}
		$url_error = $this->validate_chat_api_url($api_url);
		if ($url_error !== null) {
			$result['error'] = $url_error;
			return $result;
		}

		$data = [
			'model' => $model,
			'messages' => $this->build_payload_messages($messages),
			'stream' => !isset($opts['stream']) || (bool)$opts['stream'],
			'temperature' => $opts['temperature'] ?? 0.3,
		];
		if (!empty($tools) && is_array($tools)) {
			$payload_tools = $this->build_payload_tools($tools);
			if (!empty($payload_tools)) {
				$data['tools'] = $payload_tools;
			}
		}
		//explicit context window: llama.cpp takes it as options.num_ctx; the
		//matching max_tokens keeps the server from generating past the room
		//the caller reserved (other servers ignore unknown fields)
		if (!empty($opts['num_ctx'])) {
			$ctx = (int)$opts['num_ctx'];
			$data['options'] = ['num_ctx' => $ctx];
			$data['max_tokens'] = min(8192, intdiv($ctx, 4));
		}
		if (!empty($opts['chat_template_kwargs']) && is_array($opts['chat_template_kwargs'])) {
			$data['chat_template_kwargs'] = $opts['chat_template_kwargs'];
		}
		if (!empty($opts['extra']) && is_array($opts['extra'])) {
			$data = array_merge($data, $opts['extra']);
		}
		if ($data['stream']) {
			//ask for the authoritative token counts in a final SSE frame
			$data['stream_options'] = ['include_usage' => true];
		}
		$json_data = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		if ($json_data === false) {
			$result['error'] = 'could not encode chat payload';
			return $result;
		}

		$headers = ['Content-Type: application/json'];
		$api_key = (string)($opts['api_key'] ?? '');
		if ($api_key !== '') {
			//InWorld-style servers expect HTTP Basic with a base64
			//"username:password" pair instead of a Bearer token
			$scheme = (($opts['auth'] ?? '') === 'basic') ? 'Basic' : 'Bearer';
			$headers[] = 'Authorization: ' . $scheme . ' ' . $api_key;
		}
		$chat_url = $this->build_chat_url($api_url);

		if ($data['stream']) {
			return $this->chat_stream($chat_url, $json_data, $headers, $tools, $opts, $result);
		}

		// Non-streaming request
		$ch = curl_init();
		curl_setopt_array($ch, [
			CURLOPT_URL => $chat_url,
			CURLOPT_POST => true,
			CURLOPT_POSTFIELDS => $json_data,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_CONNECTTIMEOUT => 3,
			CURLOPT_TIMEOUT => $opts['timeout'] ?? 300,
			CURLOPT_HTTPHEADER => $headers,
			//Verify the TLS peer certificate (the Bearer/Basic credential must
			//not traverse unverified TLS)
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_SSL_VERIFYHOST => 2,
		]);
		$response = curl_exec($ch);
		$curl_error = curl_errno($ch) ? curl_error($ch) : '';
		$http_code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
		unset($ch);

		if ($curl_error !== '') {
			$result['error'] = 'curl error: ' . $curl_error;
			return $result;
		}
		if ($http_code < 200 || $http_code >= 300) {
			$result['error'] = 'HTTP ' . $http_code . ' ' . substr((string)$response, 0, 300);
			return $result;
		}
		$decoded = json_decode((string)$response, true);
		if (!is_array($decoded)) {
			$result['error'] = 'bad response body: ' . substr((string)$response, 0, 300);
			return $result;
		}
		if (!empty($decoded['error'])) {
			$result['error'] = $this->error_string($decoded['error']);
			return $result;
		}
		return $this->finish_reply($decoded, $tools, $result);
	}

	/**
	 * Assemble the reply from a decoded (non-streaming) response envelope:
	 * choices[0].message content/tool_calls, optional reasoning_content,
	 * usage, and llama.cpp timings (milliseconds).
	 */
	protected function finish_reply(array $decoded, ?array $tools, array $result): array {
		$choice = $decoded['choices'][0] ?? null;
		$message = is_array($choice) ? ($choice['message'] ?? null) : null;
		if (is_array($message)) {
			$content = $message['content'] ?? '';
			$result['content'] = is_string($content) ? trim($content) : '';
			$reasoning = $message['reasoning_content'] ?? $message['reasoning'] ?? null;
			if (is_string($reasoning)) {
				$result['thinking'] = $reasoning;
			}
			if (!empty($message['tool_calls']) && is_array($message['tool_calls'])) {
				foreach ($message['tool_calls'] as $tc) {
					if (!is_array($tc) || !isset($tc['function']['name'])) {
						continue;
					}
					$args = $tc['function']['arguments'] ?? [];
					if (is_string($args)) {
						$args = json_decode($args, true);
						if (!is_array($args)) {
							$args = [];
						}
					}
					if (!is_array($args)) {
						$args = [];
					}
					$name = (string)$tc['function']['name'];
					if ($name === '') {
						$name = $this->match_tool_name($args, $tools);
					}
					if ($name === '') {
						continue; //no name and no way to find one: not a usable call
					}
					$result['tool_calls'][] = ['name' => $name, 'arguments' => $args];
				}
			}
		}
		if (!empty($decoded['usage']) && is_array($decoded['usage'])) {
			$result['prompt_tokens'] = (int)($decoded['usage']['prompt_tokens'] ?? 0);
			$result['completion_tokens'] = (int)($decoded['usage']['completion_tokens'] ?? 0);
		}
		if (!empty($decoded['timings']) && is_array($decoded['timings'])) {
			if (isset($decoded['timings']['predicted_ms'])) {
				$result['eval_duration'] = (int)round((float)$decoded['timings']['predicted_ms']);
			}
			if (isset($decoded['timings']['prompt_ms'], $decoded['timings']['predicted_ms'])) {
				$result['total_duration'] = (int)round((float)$decoded['timings']['prompt_ms'] + (float)$decoded['timings']['predicted_ms']);
			}
		}
		if ($result['content'] === '' && empty($result['tool_calls'])) {
			$result['error'] = 'model returned an empty reply';
			return $result;
		}
		$result['ok'] = true;
		return $result;
	}

	/**
	 * chat_stream
	 * Streaming variant of chat(): the server emits SSE frames
	 * (data: {...} ... data: [DONE]). The writer splits the raw bytes into
	 * lines, folds each frame into the accumulator (content, reasoning →
	 * thinking, incremental tool-call fragments, usage, timings), notifies
	 * the caller at most once per second, and aborts on a stream error.
	 * A non-2xx response body (e.g. a JSON error object for an unknown
	 * model) is captured and surfaced instead of being masked as a generic
	 * stream error.
	 *
	 * @param string $api_url   full /v1/chat/completions URL
	 * @param string $json_data encoded payload (stream: true)
	 * @param array  $headers   request headers
	 * @param array|null $tools tool schemas, used to recover a streamed name
	 * @param array  $opts      ['timeout' => int, 'on_progress' => callable]
	 * @param array  $result    base result (kept so every path has the same shape)
	 * @return array same shape as chat()
	 */
	protected function chat_stream(string $api_url, string $json_data, array $headers, ?array $tools, array $opts, array $result): array {

		$on_progress = isset($opts['on_progress']) && is_callable($opts['on_progress']) ? $opts['on_progress'] : null;

		//accumulated state (the writer closure updates it as chunks arrive)
		$acc = [
			'line' => '',              //partial line buffer
			'content' => '',
			'thinking' => '',
			'tool_calls' => [],        //index => ['id', 'name', 'arguments' fragment]
			'prompt_tokens' => 0,
			'completion_tokens' => 0,
			'eval_duration' => 0,
			'total_duration' => 0,
			'done' => false,
			'saw_chunk' => false,
			'fatal' => '',
			'raw' => '',               //first non-data line (usually an error body)
			'last_notify' => 0.0,
		];

		//one complete line → accumulator (by reference: shared state)
		$process_line = function (string $line) use (&$acc, $tools): void {
			$line = trim($line);
			if ($line === '') {
				return;
			}
			//SSE frames are prefixed with "data:"; a raw JSON line (no
			//prefix) is normally an error body returned instead of a stream
			if (str_starts_with($line, 'data:')) {
				$line = trim(substr($line, 5));
				if ($line === '[DONE]') {
					$acc['done'] = true;
					return;
				}
			} else {
				if ($acc['raw'] === '') {
					$acc['raw'] = substr($line, 0, 300);
				}
				$obj = json_decode($line, true);
				if (is_array($obj) && !empty($obj['error'])) {
					$acc['fatal'] = $this->error_string($obj['error']);
					return;
				}
				return; //SSE metadata (event:, id:, comments) or noise
			}
			$obj = json_decode($line, true);
			if (!is_array($obj)) {
				$acc['fatal'] = 'bad stream frame: ' . substr($line, 0, 200);
				return;
			}
			if (!empty($obj['error'])) {
				$acc['fatal'] = $this->error_string($obj['error']);
				return;
			}
			//usage: the final frame (choices empty) or any frame that carries it
			if (!empty($obj['usage']) && is_array($obj['usage'])) {
				if (isset($obj['usage']['prompt_tokens'])) {
					$acc['prompt_tokens'] = (int)$obj['usage']['prompt_tokens'];
				}
				if (isset($obj['usage']['completion_tokens'])) {
					$acc['completion_tokens'] = (int)$obj['usage']['completion_tokens'];
				}
			}
			//llama.cpp timings (milliseconds)
			if (!empty($obj['timings']) && is_array($obj['timings'])) {
				if (isset($obj['timings']['predicted_ms'])) {
					$acc['eval_duration'] = (int)round((float)$obj['timings']['predicted_ms']);
				}
				if (isset($obj['timings']['prompt_ms'], $obj['timings']['predicted_ms'])) {
					$acc['total_duration'] = (int)round((float)$obj['timings']['prompt_ms'] + (float)$obj['timings']['predicted_ms']);
				}
			}
			$choice = $obj['choices'][0] ?? null;
			if (!is_array($choice)) {
				return; //usage-only frame (choices empty) or keep-alive
			}
			$delta = $choice['delta'] ?? null;
			if (!is_array($delta)) {
				return;
			}
			if (isset($delta['content']) && is_string($delta['content']) && $delta['content'] !== '') {
				$acc['saw_chunk'] = true;
				$acc['content'] .= $delta['content'];
			}
			//reasoning streams as reasoning_content (llama.cpp/Qwen) or reasoning
			$reasoning = $delta['reasoning_content'] ?? $delta['reasoning'] ?? null;
			if (is_string($reasoning) && $reasoning !== '') {
				$acc['saw_chunk'] = true;
				$acc['thinking'] .= $reasoning;
			}
			//tool calls stream as fragments: append id/name/arguments per index
			if (!empty($delta['tool_calls']) && is_array($delta['tool_calls'])) {
				foreach ($delta['tool_calls'] as $i => $tc) {
					if (!is_array($tc)) {
						continue;
					}
					$acc['saw_chunk'] = true;
					$i = (int)($tc['index'] ?? $i);
					if (!isset($acc['tool_calls'][$i])) {
						$acc['tool_calls'][$i] = ['id' => '', 'name' => '', 'arguments' => ''];
					}
					if (isset($tc['id']) && is_string($tc['id']) && $tc['id'] !== '') {
						$acc['tool_calls'][$i]['id'] = $tc['id'];
					}
					$fn = $tc['function'] ?? [];
					if (isset($fn['name']) && is_string($fn['name']) && $fn['name'] !== '') {
						$acc['tool_calls'][$i]['name'] .= $fn['name'];
					}
					if (isset($fn['arguments'])) {
						if (is_string($fn['arguments'])) {
							$acc['tool_calls'][$i]['arguments'] .= $fn['arguments'];
						} elseif (is_array($fn['arguments'])) {
							$j = json_encode($fn['arguments']);
							if ($j !== false) {
								$acc['tool_calls'][$i]['arguments'] .= $j;
							}
						}
					}
				}
			}
		};

		//throttled progress notification (at most once per second, always on done)
		$notify = function () use (&$acc, $on_progress): void {
			if ($on_progress === null) {
				return;
			}
			$now = microtime(true);
			if (!$acc['done'] && ($now - $acc['last_notify']) < 1.0) {
				return;
			}
			$acc['last_notify'] = $now;
			try {
				$on_progress([
					'thinking' => $acc['thinking'],
					'content' => $acc['content'],
					'completion_tokens' => (int)$acc['completion_tokens'],
					'done' => (bool)$acc['done'],
				]);
			} catch (Throwable $ex) {
				//progress bookkeeping must never break the transfer
			}
		};

		$writer = function ($ch, $data) use ($process_line, $notify, &$acc) {
			$acc['line'] .= (string)$data;
			$pos = 0;
			while (($nl = strpos($acc['line'], "\n", $pos)) !== false) {
				$process_line(substr($acc['line'], $pos, $nl - $pos));
				if ($acc['fatal'] !== '') {
					return 0; //abort the transfer
				}
				$pos = $nl + 1;
			}
			if ($pos > 0) {
				$acc['line'] = substr($acc['line'], $pos);
			}
			$notify();
			return strlen((string)$data);
		};

		$ch = curl_init();
		curl_setopt_array($ch, [
			CURLOPT_URL => $api_url,
			CURLOPT_POST => true,
			CURLOPT_POSTFIELDS => $json_data,
			CURLOPT_RETURNTRANSFER => false,
			CURLOPT_WRITEFUNCTION => $writer,
			CURLOPT_CONNECTTIMEOUT => 3,
			CURLOPT_TIMEOUT => $opts['timeout'] ?? 300,
			CURLOPT_HTTPHEADER => $headers,
			//Verify the TLS peer certificate (the Bearer/Basic credential must
			//not traverse unverified TLS)
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_SSL_VERIFYHOST => 2,
		]);

		$response = curl_exec($ch);
		$curl_error = curl_errno($ch) ? curl_error($ch) : '';
		$http_code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
		unset($ch);

		//a final line without a trailing newline still has to be processed
		if ($acc['fatal'] === '' && $acc['line'] !== '') {
			$process_line($acc['line']);
			$acc['line'] = '';
			$notify();
		}
		if ($acc['fatal'] !== '') {
			$result['error'] = $acc['fatal'];
			return $result;
		}
		if ($curl_error !== '') {
			$result['error'] = 'curl error: ' . $curl_error;
			return $result;
		}
		if (!$acc['done']) {
			$hint = $acc['raw'] !== '' ? ': ' . $acc['raw'] : '';
			if ($http_code < 200 || $http_code >= 300) {
				$result['error'] = 'HTTP ' . $http_code . $hint;
				return $result;
			}
			$result['error'] = $acc['saw_chunk'] ? 'stream ended before the model finished' : 'stream produced no data (timeout?)' . $hint;
			return $result;
		}

		//assemble the reply: shape tool calls the same way chat() does
		$content = trim($acc['content']);
		$tool_calls = [];
		ksort($acc['tool_calls']);
		foreach ($acc['tool_calls'] as $tc) {
			$args = [];
			if ($tc['arguments'] !== '') {
				$decoded_args = json_decode($tc['arguments'], true);
				if (is_array($decoded_args)) {
					$args = $decoded_args;
				}
			}
			//some models stream the call without a name: recover it from the
			//argument keys against the provided tool schemas
			$name = $tc['name'] !== '' ? $tc['name'] : $this->match_tool_name($args, $tools);
			if ($name === '') {
				continue; //no name and no way to find one: not a usable call
			}
			$tool_calls[] = [
				'name' => $name,
				'arguments' => $args,
			];
		}
		if ($content === '' && empty($tool_calls)) {
			$result['error'] = 'model returned an empty reply';
			return $result;
		}
		$result['content'] = $content;
		$result['tool_calls'] = $tool_calls;
		$result['thinking'] = $acc['thinking'];
		$result['prompt_tokens'] = $acc['prompt_tokens'];
		$result['completion_tokens'] = $acc['completion_tokens'];
		$result['eval_duration'] = $acc['eval_duration'];
		$result['total_duration'] = $acc['total_duration'];
		$result['ok'] = true;
		$notify();
		return $result;
	}

	/**
	 * Render a response error (string or {message, type, ...} object) as a
	 * single human-readable string.
	 */
	protected function error_string(mixed $error): string {
		if (is_string($error)) {
			return $error;
		}
		if (is_array($error)) {
			return (string)($error['message'] ?? ($error['error'] ?? 'API error'));
		}
		return 'API error';
	}

}