<?php

//define the template class
interface language_model_interface {

	/**
	 * get_models — the models the engine's server offers.
	 * On success: a list of ['model' => <name>] entries.
	 * On failure: ['error' => <message>] with a flat string message
	 * (callers check isset($models['error']) before iterating).
	 */
	public function get_models() : array;

	/**
	 * request — single-prompt completion (the legacy request path).
	 * Non-streaming: returns the model's reply as a plain string, or ''
	 * on any failure (transport error, undecodable body, API error) —
	 * callers must not expect envelopes, false, or error text.
	 * Streaming: the engine echoes the raw stream to the output; the
	 * return value is unused.
	 */
	public function request(string $model, array $content);

	// Multi-message chat with optional tool calling (streaming + thinking
	// where the engine supports it: every engine except language_model_local;
	// the OpenAI-compatible engines share language_model_openai_compat).
	// $messages: array of ['role','content','name'?,'tool_calls'?,'images'?] (Ollama /api/chat format)
	// $tools: array of tool schemas (Ollama 'tools' format) or null
	// $opts: ['temperature' => float, 'timeout' => int, 'api_url' => string,
	//        'think' => bool, 'stream' => bool, 'on_progress' => callable]
	// Returns ['ok' => bool, 'content' => string, 'tool_calls' => array,
	//          'thinking' => string, 'prompt_tokens' => int, 'completion_tokens' => int,
	//          'eval_duration' => int, 'total_duration' => int, 'error' => string]
	public function chat(string $model, array $messages, ?array $tools = null, array $opts = []): array;

	// URL reading support
	// Engines that do not fetch URLs must return a no-intent result / no URLs
	public function parse_read_prompt(string $prompt, ?string $language = null): array;
	public function get_intent_keywords(string $language): array;
	public function find_intent_keywords(string $text, array $keywords): array;
	public function extract_url(string $text): ?string;
	public function detect_language(string $text): string;
	public function extract_urls(string $text): array;
}
