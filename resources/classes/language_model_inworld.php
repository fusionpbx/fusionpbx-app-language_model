<?php

/**
 * language_model_inworld class
 *
 * InWorld AI LLM gateway (https://api.inworld.ai).
 *
 * The API is OpenAI chat-completions compatible:
 *   - List models: GET  https://api.inworld.ai/llm/v1alpha/models
 *   - Chat:        POST https://api.inworld.ai/v1/chat/completions
 *
 * The language_model.api_key setting is a base64 encoded "username:password"
 * pair and is passed as-is in an HTTP Basic Authorization header for both
 * endpoints.
 *
 * A model name from the models list (e.g. "gemini-2.5-flash-lite") can be
 * sent directly; "auto" lets InWorld pick the best model (smart routing).
 *
 * Chat (including tool calling, when the routed model supports it) is
 * implemented by the shared OpenAI-compatible base class; this engine adds
 * the configured api_url/api_key/api_model defaults and the Basic auth.
 */
//shared OpenAI-compatible chat implementation (loaded explicitly so a
//stale autoloader cache in the web context cannot hide the new file)
if (!class_exists('language_model_openai_compat')) {
	require_once __DIR__ . '/language_model_openai_compat.php';
}
class language_model_inworld extends language_model_openai_compat implements language_model_interface {

	private $api_key;
	public $api_url;
	public $api_model;
	public $stream;
	public $stream_logged = false;

	private $permission_read_url;

	public function __construct() {
		global $settings, $config;

		// Get the API settings
		$this->api_key = $settings->get('language_model', 'api_key', '');
		$this->api_url = $settings->get('language_model', 'api_url', '');
		$this->api_model = $settings->get('language_model', 'api_model', 'auto');

		//get the config object if not already defined
		if (empty($config)) {
			$config = new config;
		}

		// URL reading is only permitted when the setting explicitly allows it
		$this->permission_read_url = $config->get('language_model.permissions.read.url', 'deny');
	}

	// Callback function to handle streaming data
	private function stream_callback($ch, $data) {
		//the Stop button aborts the browser's fetch: when the client is
		//gone, abort the curl transfer (returning 0) — the closed connection
		//makes the model server cancel the generation
		if (connection_aborted()) {
			return 0;
		}
		// Log the first chunk received so API errors are visible in the debug log
		if (empty($this->stream_logged)) {
			$this->stream_logged = true;
			$this->debug_log('STREAM FIRST CHUNK ('.strlen($data).') bytes: '.str_replace("\n", '', substr($data, 0, 300)));
		}
		// Process the data here (e.g., echo or write to a file)
		echo $data; // Example: output the data as it is received
		flush(); // Make sure the output is sent immediately
		ob_flush();
		return strlen($data); // Return the length of the data processed
	}
	/**
	 * Safely fetch content from a URL.
	 * Only allows http/https, blocks private/internal addresses, enforces size limit.
	 */
	private function fetch_url_content(string $url, int $max_bytes = 524288): string {
		// Parse and validate the URL
		$parsed = parse_url($url);

		if (!$parsed || empty($parsed['scheme']) || empty($parsed['host'])) {
			return '';
		}

		// Only allow http and https
		if (!in_array(strtolower($parsed['scheme']), ['http', 'https'], true)) {
			return '';
		}

		// Resolve hostname and block private/internal addresses (SSRF protection)
		$ip = gethostbyname($parsed['host']);
		if ($ip === $parsed['host']) {
			// DNS resolution failed
			return '';
		}

		$packed = inet_pton($ip);
		if ($packed === false) {
			return '';
		}

		// IPv6 checks: ::1, fe80::/10, fc00::/7 and IPv4-mapped forms
		if (strlen($packed) === 16) {
			$first_byte = unpack('C', $packed)[1];
			$second_byte = unpack('C2', $packed)[2];
			$is_loopback = ($packed === inet_pton('::1'));
			$is_link_local = ($first_byte === 0xfe && ($second_byte & 0xc0) === 0x80);
			$is_unique_local = (($first_byte & 0xfe) === 0xfc);
			if ($is_loopback || $is_link_local || $is_unique_local) {
				return '';
			}
			// Unmap IPv4-mapped IPv6 (::ffff:a.b.c.d) so the IPv4 checks below apply
			if (substr($packed, 0, 10) === str_repeat("\x00", 10) && substr($packed, 10, 2) === "\xff\xff") {
				$packed = substr($packed, 12);
			}
		}

		// IPv4 checks (also reached for unmapped IPv4-mapped IPv6 addresses)
		if (strlen($packed) === 4) {
			// 10.0.0.0/8, 172.16.0.0/12, 192.168.0.0/16, 127.0.0.0/8, 169.254.0.0/16, 0.0.0.0/8, 100.64.0.0/10
			$first_octet = unpack('C', $packed)[1];
			$second_octet = unpack('C2', $packed)[2];
			if ($first_octet === 10
				|| ($first_octet === 172 && $second_octet >= 16 && $second_octet <= 31)
				|| ($first_octet === 192 && $second_octet === 168)
				|| $first_octet === 127
				|| ($first_octet === 169 && $second_octet === 254)
				|| ($first_octet === 100 && $second_octet >= 64 && $second_octet <= 127)
				|| $first_octet === 0) {
				return '';
			}
		}

		// Build the full URL with the resolved IP to prevent DNS-rebinding between check and fetch
		//CURLOPT_RESOLVE takes an array of "HOST:PORT:IP" entries (a string is a
		//TypeError and an "IP:PORT" entry alone cannot be parsed, which silently
		//disabled the pinning that prevents DNS rebinding)
		$replacement = [$parsed['host'] . ':' . ($parsed['port'] ?? ($parsed['scheme'] === 'https' ? 443 : 80)) . ':' . $ip];
		//Keep the hostname in the URL (an IP-substituted URL breaks TLS: no SNI
		//and the certificate would not match the host), and pin the checked IP
		//with CURLOPT_RESOLVE below so curl cannot re-resolve to another address
		$safe_url = $url;

		$headers = [];

		//Count the bytes as they arrive and abort when over the limit:
		//CURLOPT_MAXFILESIZE only applies when the server sends Content-Length, so a
		//chunked response (no header) would otherwise be read into memory without any
		//limit
		$bytes = 0;
		$over_limit = false;
		$content = '';
		$writer = function ($ch, $data) use (&$bytes, &$over_limit, &$content, $max_bytes) {
			$bytes += strlen($data);
			if ($bytes > $max_bytes) {
				$over_limit = true;
				return 0; //abort the transfer
			}
			$content .= $data;
			return strlen($data);
		};

		// Fetch with curl
		$ch = curl_init();
		curl_setopt_array($ch, [
			CURLOPT_URL => $safe_url,
			CURLOPT_RESOLVE => $replacement,	// Pin the resolved IP (prevents DNS-rebinding bypass)
			CURLOPT_RETURNTRANSFER => false,
			CURLOPT_WRITEFUNCTION => $writer,	// Enforce the size cap on chunked responses too
			CURLOPT_FOLLOWLOCATION => false,	// No redirects (prevents bypass)
			CURLOPT_CONNECTTIMEOUT => 5,
			CURLOPT_TIMEOUT => 15,
			CURLOPT_MAXFILESIZE => $max_bytes,	// Hard cap on response size
			CURLOPT_HTTPHEADER => $headers,
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_SSL_VERIFYHOST => 2,
		]);

		curl_exec($ch);
		if ($over_limit || curl_errno($ch)) {
			unset($ch);
			return '';
		}

		$http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		unset($ch);

		if ($http_code < 200 || $http_code >= 300) {
			return '';
		}

		return (string) $content;
	}

	/**
	 * Extract all valid URLs found in the text.
	 * Supports http(s), ftp, and protocol-less domains.
	 *
	 * @return string[] Array of normalised URLs (https:// prepended when missing)
	 */
	function extract_urls(string $text): array {
		$pattern = '@
			(?:https?|ftp)://            # with protocol
			[a-z0-9.-]+                   # domain
			(?::\d+)?                     # optional port
			(?:/[^\s<>"\'|^`]*)?          # path + query + fragment
			|
			(?<![\w.-])                    # not preceded by word char, dot, or dash
			(?:www\.)?                    # optional www
			(?:                            # domain
				[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?
				(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*
				\.[a-z]{2,63}
			)
			(?::\d+)?                     # optional port
			(?:/[^\s<>"\'|^`]*)?          # path + query + fragment
		@ix';

		if (!preg_match_all($pattern, $text, $m)) {
			return [];
		}

		$urls = [];
		foreach ($m[0] as $url) {
			if (!preg_match('/^[a-z]+:\/\//i', $url)) {
				$url = 'https://' . $url;
			}
			$urls[] = $url;
		}

		return array_values(array_unique($urls));
	}

	/**
	 * Extract the first valid URL found in the text.
	 *
	 * @return string|null URL (https:// prepended when missing) or null when none found
	 */
	public function extract_url(string $text): ?string {
		$urls = $this->extract_urls($text);
		return !empty($urls) ? $urls[0] : null;
	}

	/**
	 * Parse a prompt for a "read this URL" intent.
	 * The InWorld engine treats any URL found in the prompt as read intent.
	 *
	 * @param string      $prompt   User prompt text
	 * @param string|null $language ISO 639-1 code, or null to auto-detect
	 *
	 * @return array intent, url, language and matched_keywords
	 */
	public function parse_read_prompt(string $prompt, ?string $language = null): array {
		$url = $this->extract_url($prompt);

		return [
			'intent'           => $url !== null,
			'url'              => $url,
			'language'         => $language ?? 'auto',
			'matched_keywords' => [],
		];
	}

	// No intent keywords for the InWorld engine (all URLs are fetched)
	public function get_intent_keywords(string $language): array {
		return [];
	}

	// No intent keywords for the InWorld engine (all URLs are fetched)
	public function find_intent_keywords(string $text, array $keywords): array {
		return [];
	}

	// The InWorld engine does not auto-detect the language
	public function detect_language(string $text): string {
		return 'en';
	}

	/**
	 * Write a debug message to the language_model log file.
	 *
	 * Opt-in: prompts may contain personal data, so nothing is written
	 * unless the language_model.debug_log setting is enabled. The log is a
	 * single file capped at 5 MB (one generation of history).
	 */
	private function debug_log(string $message): void {
		global $settings;

		$debug_enabled = (string)$settings->get('language_model', 'debug_log', 'false');
		if (!in_array(strtolower($debug_enabled), ['true', 't', '1', 'yes'], true)) {
			return;
		}

		$log_file = '/var/log/fusionpbx/language_model_debug.log';
		$timestamp = date('Y-m-d H:i:s');
		$line = "[{$timestamp}] [inworld] {$message}" . PHP_EOL;

		// Ensure the log directory exists (not world-writable)
		$dir = dirname($log_file);
		if (!is_dir($dir)) {
			@mkdir($dir, 0755, true);
		}
		@chmod($dir, 0755);

		//single-generation rotation: start over once the file reaches 5 MB
		if (@filesize($log_file) >= 5242880) {
			@unlink($log_file);
		}

		// Prompts may contain personal data: keep the log owner/group readable only
		@file_put_contents($log_file, $line, FILE_APPEND | LOCK_EX);
		@chmod($log_file, 0640);
	}

	/**
	 * chat
	 * Multi-message chat with tool calling on the InWorld
	 * OpenAI-compatible /v1/chat/completions endpoint. The shared
	 * implementation does the request; this engine injects its configured
	 * api_url/api_key/api_model when the caller did not override them and
	 * selects HTTP Basic auth (the api_key is a base64 "username:password"
	 * pair), then delegates.
	 */
	public function chat(string $model, array $messages, ?array $tools = null, array $opts = []): array {
		if (empty($opts['api_url'])) {
			$opts['api_url'] = $this->api_url;
		}
		$opts['api_key'] = $opts['api_key'] ?? $this->api_key;
		if ($model === '' && empty($opts['api_model'])) {
			$opts['api_model'] = $this->api_model;
		}
		//InWorld authenticates with HTTP Basic, not Bearer
		$opts['auth'] = $opts['auth'] ?? 'basic';
		return parent::chat($model, $messages, $tools, $opts);
	}

	public function get_models() : array {

		// Set the default empty array
		$response = [];

		// Return a readable error when no API key is configured
		if (empty($this->api_key)) {
			$response['error'] = "no InWorld API key configured\n";
			return $response;
		}

		// Set the url
		if (empty($this->api_url)) {
			$this->api_url = 'https://api.inworld.ai';
		}

		// Set the api url endpoint
		$api_url = $this->api_url . '/llm/v1alpha/models';

		// Initialize curl session
		$ch = curl_init();

		// Set curl options
		curl_setopt($ch, CURLOPT_URL, $api_url);

		// set the request headers (the API key is a base64 user:pass pair)
		curl_setopt($ch, CURLOPT_HTTPHEADER, array(
			'Authorization: Basic '.$this->api_key,
			'Content-Type: application/json'
		));

		// Set timeouts
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);
		curl_setopt($ch, CURLOPT_TIMEOUT, 5);

		// Enforce TLS certificate verification
		curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
		curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);

		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

		// Execute the request Note: The response will be empty if stream is true
		$response_body = curl_exec($ch);

		// Check for errors
		if (curl_errno($ch)) {
			$response['error'] = curl_error($ch) . ' (' . curl_errno($ch) . ')';
			unset($ch);
			return $response;
		}

		// Decode the JSON response
		$decoded_response = json_decode($response_body, true);

		// Check for JSON error
		if (json_last_error() !== JSON_ERROR_NONE) {
			$response['error'] = "JSON Decode Error: " . json_last_error_msg() . "\n";
		}
		elseif (is_array($decoded_response)) {

			// "auto" lets InWorld pick the best model (smart routing)
			$response[] = [
				'model' => 'auto',
				'provider' => 'inworld',
			];

			// Build the array of the list of models
			if (!empty($decoded_response['models']) && is_array($decoded_response['models'])) {
				$seen = [];
				foreach($decoded_response['models'] as $row) {
					if (!is_array($row) || empty($row['model'])) {
						continue;
					}
					// Skip models the account does not support
					if (isset($row['isSupported']) && $row['isSupported'] !== true) {
						continue;
					}
					// The same model can be offered by multiple providers, only list it once
					if (isset($seen[$row['model']])) {
						continue;
					}
					$seen[$row['model']] = true;
					$response[] = [
						'model' => $row['model'],
						'provider' => $row['provider'] ?? '',
					];
				}
			}
			elseif (isset($decoded_response['error']) && !empty($decoded_response['error']['message'])) {
				// The API returned an error (e.g. invalid API key)
				$response['error'] = $decoded_response['error']['message'] . "\n";
			}
		}

		// Close curl session
		unset($ch);

		return $response;
	}

	public function request(string $model, array $content) {

		// Define the global variables
		global $settings;

		// Return if content is empty
		if (empty($content)) {
			return '';
		}

		//contract: '' on failure (the reason goes to the debug log when enabled)
		if (empty($this->api_key)) {
			$this->debug_log('request: InWorld API key is not configured');
			return '';
		}

		// Set the default model
		if (empty($model)) {
			$this->api_model = $settings->get('language_model', 'api_model', 'auto');
		}

		// Use the selected model
		if (!empty($model)) {
			$this->api_model = $model;
		}

		// Set default empty string
		$response = '';

		// Set to stream or not to stream
		$stream = $this->stream;

		// Turn off output buffering
		if ($stream) {
			while (ob_get_level() > 0) {
				ob_end_flush();
			}
			ob_implicit_flush(true);
		}

		// Debug: log the original prompt
		$this->debug_log("ORIGINAL PROMPT: " . ($content['prompt'] ?? '(empty)'));

		// URL reading is only permitted when the setting explicitly allows it
		$this->debug_log("URL READ PERMISSION: " . $this->permission_read_url);

		// Fetch URL content if one or more URLs are found in the AI prompt
		$urls = [];
		if ($this->permission_read_url === 'allow') {

			// Extract all URLs (if any) from the user's prompt text
			if (!empty($content['prompt']) && is_string($content['prompt'])) {
				$urls = $this->extract_urls($content['prompt']);
			}

			// Also honour a dedicated 'urls' key (array or string) for convenience
			if (!empty($content['urls'])) {
				if (is_array($content['urls'])) {
					$urls = array_merge($urls, $content['urls']);
				} elseif (is_string($content['urls'])) {
					$urls[] = $content['urls'];
				}
			}

			// De-duplicate while preserving order, drop blank entries
			$urls = array_values(array_unique(array_filter(
				$urls,
				static function ($u) { return is_string($u) && trim($u) !== ''; }
			)));
		}

		// Debug: log the detected URLs
		if (!empty($urls)) {
			$this->debug_log("DETECTED URLS (" . count($urls) . "): " . implode(', ', $urls));
		} else {
			$this->debug_log("DETECTED URLS: none found in prompt");
		}

		if (!empty($urls)) {
			$context_parts = [];

			foreach ($urls as $url) {
				$fetch_result = $this->fetch_url_content($url);
				if ($fetch_result !== '') {
					$this->debug_log("FETCH OK: {$url} (" . strlen($fetch_result) . " bytes)");
					$context_parts[] = "Content from {$url}:\n```\n" . $fetch_result . "\n```";
				} else {
					$this->debug_log("FETCH FAILED: {$url}");
				}
			}

			if (!empty($context_parts)) {
				if (empty($content['prompt'])) {
					$content['prompt'] = '';
				}
				$content['prompt'] .= "\n\n" . implode("\n\n", $context_parts);
			}
		}

		// Debug: log the final prompt (truncated to 2000 chars)
		$final_prompt = $content['prompt'] ?? '';
		$truncated = (strlen($final_prompt) > 2000)
			? substr($final_prompt, 0, 2000) . '... [TRUNCATED, total ' . strlen($final_prompt) . ' chars]'
			: $final_prompt;
		$this->debug_log("FINAL PROMPT (after URL injection): " . $truncated);

		// Prepare the request (OpenAI chat completions format)
		$data['model'] = $this->api_model;
		$data['messages'][0]['role'] = 'user';
		$data['messages'][0]['content'] = $content['prompt'];
		$data['stream'] = $stream;

		/*
		curl --request POST \
		  --url https://api.inworld.ai/v1/chat/completions \
		  --header 'Authorization: <api_key>' \
		  --header 'Content-Type: application/json' \
		  --data '{
		  "model": "auto",
		  "messages": [
		    {
		      "role": "user",
		      "content": "Hello!"
		    }
		  ],
		  "extra_body": {
		    "models": [
		      "openai/gpt-4o-mini",
		      "google-ai-studio/gemini-2.5-flash-lite"
		    ],
		    "sort": [
		      "price"
		    ]
		  }
		}'
		*/

		// Constrain the InWorld smart router when a caller supplies an
		// "extra_body" (e.g. "models" to restrict the candidates, "sort" to rank them)
		if (!empty($content['extra_body']) && is_array($content['extra_body'])) {
			$data['extra_body'] = $content['extra_body'];
		}

		// Convert data to JSON
		$json_data = json_encode($data);

		// Initialize curl session
		$ch = curl_init();

		// Set the url
		if (empty($this->api_url)) {
			$this->api_url = 'https://api.inworld.ai';
		}
		$api_url = $this->api_url . '/v1/chat/completions';

		// Set curl options
		curl_setopt($ch, CURLOPT_URL, $api_url);
		curl_setopt($ch, CURLOPT_POST, true);
		curl_setopt($ch, CURLOPT_POSTFIELDS, $json_data);

		// Set the request headers (the API key is a base64 user:pass pair)
		curl_setopt($ch, CURLOPT_HTTPHEADER, array(
			'Authorization: Basic '.$this->api_key,
			'Content-Type: application/json'
		));

		// Set timeouts
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
		curl_setopt($ch, CURLOPT_TIMEOUT, 300);

		// Enforce TLS certificate verification
		curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
		curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);

		// Stream the response
		if ($stream) {
			curl_setopt($ch, CURLOPT_RETURNTRANSFER, false);
			curl_setopt($ch, CURLOPT_WRITEFUNCTION, array($this, 'stream_callback'));
		} else {
			curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		}

		// Execute the request Note: The response will be empty if stream is true
		$response = curl_exec($ch);

		// Debug: capture the transport result so silent API failures are diagnosable
		$http_code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		$curl_error = curl_errno($ch) ? curl_error($ch) : 'none';
		$this->debug_log("REQUEST SENT: model={$this->api_model} stream=".($stream ? 'true' : 'false')
			." http_code={$http_code} curl_error={$curl_error} key_len=" . strlen((string)$this->api_key));

		// Stream mode: when the API rejects the request (bad key, unknown model, ...)
		// the error body is not framed with "data:" so the web UI would silently
		// show nothing. Append an SSE error event the UI can display.
		if ($stream && $http_code >= 400) {
			$err = 'InWorld API error (HTTP ' . $http_code . ')';
			$this->debug_log("STREAM ERROR emitted to client: {$err}");
			echo 'data: ' . json_encode(['error' => $err]) . "\n\n";
			echo 'data: [DONE]' . "\n\n";
			flush();
			ob_flush();
		}

		// Stream mode: curl-level failure (DNS, proxy, TLS, timeout) sends no data at all
		if ($stream && curl_errno($ch) && empty($this->stream_logged)) {
			$err = 'InWorld request failed: ' . curl_error($ch);
			$this->debug_log("STREAM CURL FAILURE emitted to client: {$err}");
			echo 'data: ' . json_encode(['error' => $err]) . "\n\n";
			echo 'data: [DONE]' . "\n\n";
			flush();
			ob_flush();
		}

		// Response Stream: false
		if (!$stream) {
			// Check for errors
			if (curl_errno($ch)) {
				echo "error ". curl_error($ch)."\n";
				echo "error code ".curl_errno($ch)."\n";
				return ''; //contract: '' on failure (transport error)
			}

			// Decode and display JSON response if valid
			$decoded_response = json_decode($response, true);

			// Check for JSON error
			if (json_last_error() !== JSON_ERROR_NONE) {
				$response = ''; //contract: '' on failure (undecodable body)
			}

			// Report API errors (invalid key, unknown model, ...) via the debug log;
			// the contract for request() is '' on failure, never error text
			if (json_last_error() === JSON_ERROR_NONE && is_array($decoded_response) && !empty($decoded_response['error'])) {
				$api_error = $decoded_response['error'];
				if (is_array($api_error)) {
					$api_error = (string)($api_error['message'] ?? '');
				}
				$this->debug_log('request API error: ' . (string)$api_error);
				return '';
			}

			// Return response message content only
			if (!empty($decoded_response['choices'][0]['message']['content'])) {
				return $decoded_response['choices'][0]['message']['content'];
			}
		}

		// Close curl session
		unset($ch);

		return $response;
	}
}
