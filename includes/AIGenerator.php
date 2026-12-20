<?php

namespace WpComet\AISays;

defined('ABSPATH') || exit;

/**
 * AI Description Generator supporting Google Gemini and OpenAI.
 */
class AIGenerator
{
    public const GEMINI_FALLBACK_MODELS = [
        'gemini-3.6-flash',
        'gemini-3.5-flash',
        'gemini-3.5-flash-lite',
    ];

    private $provider;
    private $api_key;
    private string $last_used_model = '';
    private bool $last_used_fallback = false;
    private string $last_primary_model = '';
    private string $last_fallback_reason = '';
    private static $instance = null;

    public function __construct()
    {
        $this->provider = Config::get_option(Config::KEY_PROVIDER, 'gemini');

        if ('gemini' === $this->provider) {
            $this->api_key = Config::get_option(Config::KEY_GEMINI_KEY, '');
        } else {
            $this->api_key = Config::get_option(Config::KEY_OPENAI_KEY, '');
        }

        $this->init_ajax_hooks();
    }

    /**
     * Register AJAX endpoints with security checks.
     */
    private function init_ajax_hooks(): void
    {
        add_action('wp_ajax_wpcmt_aisays_generate_ai_description', [$this, 'generate_description_ajax']);
        add_action('wp_ajax_wpcmt_aisays_save_ai_description', [$this, 'save_description_ajax']);
        add_action('wp_ajax_wpcmt_aisays_get_ai_description', [$this, 'get_description_ajax']);
        add_action('wp_ajax_wpcmt_aisays_delete_ai_description', [$this, 'delete_description_ajax']);
        add_action('wp_ajax_wpcmt_aisays_generate_single_ai_description', [$this, 'generate_single_ajax']);
    }

    public static function get_instance(): self
    {
        if (null === self::$instance) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    /**
     * Generate description for a product.
     *
     * @param \WC_Product $product
     * @return string|false
     */
    public function generate_description($product)
    {
        if (is_numeric($product)) {
            $product = wc_get_product($product);
        }

        if (!$product instanceof \WC_Product) {
            return 'AI Error: ' . esc_html__('Invalid product.', 'comet-ai-says');
        }

        // Refresh active provider & key in case settings were updated during this request lifecycle.
        $this->provider = Config::get_option(Config::KEY_PROVIDER, 'gemini');
        $this->api_key  = ('gemini' === $this->provider)
            ? Config::get_option(Config::KEY_GEMINI_KEY, '')
            : Config::get_option(Config::KEY_OPENAI_KEY, '');
        $this->last_used_model      = '';
        $this->last_used_fallback   = false;
        $this->last_primary_model   = '';
        $this->last_fallback_reason = '';

        if (empty($this->api_key)) {
            return 'AI Error: ' . esc_html__('API key is missing. Please configure your API key in Settings.', 'comet-ai-says');
        }

        $product_id = $product->get_id();
        $product_language = get_post_meta($product_id, '_wpcmt_aisays_language', true);

        if (empty($product_language) || 'global' === $product_language) {
            $language = Config::get_option(Config::KEY_LANGUAGE, 'english');
        } else {
            $language = $product_language;
        }

        $product_name      = $product->get_name();
        $short_description = $product->get_short_description();
        $tags              = wp_get_post_terms($product_id, 'product_tag', ['fields' => 'names']);
        $categories        = wp_get_post_terms($product_id, 'product_cat', ['fields' => 'names']);
        $attributes        = $product->get_attributes();
        $store_context     = get_bloginfo('name');

        $prompt_template = Config::get_option(Config::KEY_PROMPT_TEMPLATE, '');
        if (empty($prompt_template)) {
            $prompt_template = Config::get_default_prompt_template();
        }

        // Format attributes
        $attributes_string = '';
        if (!empty($attributes)) {
            foreach ($attributes as $attribute) {
                if (is_a($attribute, 'WC_Product_Attribute')) {
                    if ($attribute->is_taxonomy()) {
                        $terms = wp_get_post_terms($product_id, $attribute->get_name(), ['fields' => 'names']);
                        if (!empty($terms) && !is_wp_error($terms)) {
                            $attributes_string .= '- ' . wc_attribute_label($attribute->get_name()) . ': ' . implode(', ', $terms) . "\n";
                        }
                    } else {
                        $attributes_string .= '- ' . wc_attribute_label($attribute->get_name()) . ': ' . implode(', ', $attribute->get_options()) . "\n";
                    }
                } elseif (is_array($attribute)) {
                    if (!empty($attribute['is_taxonomy'])) {
                        $terms = wp_get_post_terms($product_id, $attribute['name'], ['fields' => 'names']);
                        if (!empty($terms) && !is_wp_error($terms)) {
                            $attributes_string .= '- ' . wc_attribute_label($attribute['name']) . ': ' . implode(', ', $terms) . "\n";
                        }
                    } else {
                        $attributes_string .= '- ' . wc_attribute_label($attribute['name']) . ': ' . ($attribute['value'] ?? '') . "\n";
                    }
                }
            }
        }

        $image_analysis = $this->get_featured_image_analysis($product_id);
        $introduction   = Config::get_language_part($language, 'intro');
        $instructions   = Config::get_language_part($language, 'instructions');

        $prompt = str_replace(
            [
                '{introduction}',
                '{product_name}',
                '{short_description}',
                '{categories}',
                '{tags}',
                '{store_context}',
                '{attributes}',
                '{image_analysis}',
                '{instructions}',
            ],
            [
                $introduction,
                $product_name,
                $short_description ?: __('No short description provided', 'comet-ai-says'),
                !empty($categories) && !is_wp_error($categories) ? implode(', ', $categories) : __('No categories', 'comet-ai-says'),
                !empty($tags) && !is_wp_error($tags) ? implode(', ', $tags) : __('No tags', 'comet-ai-says'),
                $store_context,
                $attributes_string ?: __('No specifications provided', 'comet-ai-says'),
                $image_analysis ?: __('No image analysis available', 'comet-ai-says'),
                $instructions,
            ],
            $prompt_template
        );

        $this->log_debug('Prompt sent: ' . $prompt);

        switch ($this->provider) {
            case 'openai':
                AdminInterface::track_usage('generation');
                return $this->call_openai_api($prompt, $product_id);

            case 'gemini':
            default:
                AdminInterface::track_usage('generation');
                return $this->call_gemini_api($prompt, $product_id);
        }
    }

    /**
     * Log debug message when debug mode and WP_DEBUG_LOG are active.
     */
    private function log_debug(string $message): void
    {
        if (Plugin::$debug && defined('WP_DEBUG_LOG') && WP_DEBUG_LOG) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            error_log('Comet AI Says - ' . $message);
        }
    }

    /**
     * Static helper for direct invocation.
     */
    public static function generate_for_product($product_or_id)
    {
        $instance = self::get_instance();
        $product  = is_a($product_or_id, 'WC_Product') ? $product_or_id : wc_get_product($product_or_id);

        return $product ? $instance->generate_description($product) : false;
    }

    /**
     * Get image analysis context for prompt.
     */
    private function get_featured_image_analysis(int $product_id): string
    {
        $featured_image_id = get_post_thumbnail_id($product_id);
        if (!$featured_image_id) {
            return __('No featured image available for analysis.', 'comet-ai-says');
        }

        $image_url = wp_get_attachment_image_url($featured_image_id, 'large');
        if (!$image_url) {
            return __('Featured image could not be processed.', 'comet-ai-says');
        }

        $image_alt     = get_post_meta($featured_image_id, '_wp_attachment_image_alt', true);
        $image_caption = wp_get_attachment_caption($featured_image_id);

        $analysis_context = '';
        if ($image_alt) {
            /* translators: %s: Alternative text for the product image. */
            $analysis_context .= sprintf(__('Image alt text: "%s". ', 'comet-ai-says'), $image_alt);
        }
        if ($image_caption) {
            /* translators: %s: Caption for the product image. */
            $analysis_context .= sprintf(__('Image caption: "%s". ', 'comet-ai-says'), $image_caption);
        }

        return $analysis_context . __('The product has a featured image showing the actual item. Incorporate visual cues from the image into the description.', 'comet-ai-says');
    }

    /**
     * Get resilient Gemini fallback candidate models, optionally excluding the active primary model.
     *
     * @return string[]
     */
    public static function get_gemini_fallback_models(?string $exclude_model = null): array
    {
        if (null === $exclude_model || '' === $exclude_model) {
            return self::GEMINI_FALLBACK_MODELS;
        }

        return array_values(array_filter(
            self::GEMINI_FALLBACK_MODELS,
            static fn(string $candidate): bool => $candidate !== $exclude_model
        ));
    }

    /**
     * Determine model-specific Gemini thinkingConfig to prevent hidden reasoning tokens from stalling generation.
     *
     * @return array<string, mixed>
     */
    public static function get_gemini_thinking_config(string $model): array
    {
        $m = strtolower(trim($model));
        if ('' === $m) {
            return [];
        }

        $minimal_models = [
            'gemini-3.6-flash',
            'gemini-3.5-flash',
            'gemini-flash-lite-latest',
            'gemini-3.1-flash-lite',
            'gemini-3.1-flash-lite-preview',
        ];

        if (in_array($m, $minimal_models, true)) {
            return ['thinkingLevel' => 'MINIMAL'];
        }

        if (0 === strpos($m, 'gemini-2.5-flash')) {
            return ['thinkingBudget' => 0];
        }

        if (
            0 === strpos($m, 'gemini-3') ||
            0 === strpos($m, 'gemini-4') ||
            'gemini-flash-latest' === $m ||
            'gemini-pro-latest' === $m
        ) {
            return ['thinkingLevel' => 'LOW'];
        }

        return [];
    }

    /**
     * Determine primary request timeout in seconds for a Gemini model.
     *
     * Flash models with fallback recovery fail over at 15s so upstream congestion stalls
     * (e.g. 0-byte hangs on 3.8/3.7) recover quickly instead of waiting 30s before fallback.
     */
    public static function get_gemini_primary_timeout(string $model): int
    {
        $m             = strtolower(trim($model));
        $has_fallbacks = !empty(self::get_gemini_fallback_models($model));

        $is_flagship_reasoning = (
            false !== strpos($m, 'pro') ||
            false !== strpos($m, 'argon')
        );

        if ($is_flagship_reasoning) {
            return $has_fallbacks ? 25 : 35;
        }

        return $has_fallbacks ? 12 : 25;
    }

    /**
     * Format a concise fallback trigger summary for admin notifications and logs.
     */
    public static function format_fallback_reason(
        int $error_code,
        string $status,
        string $error_message,
        bool $is_timeout = false,
        int $timeout_seconds = 15
    ): string {
        if (
            $is_timeout ||
            false !== strpos($error_message, 'cURL error 28') ||
            false !== stripos($error_message, 'timed out')
        ) {
            /* translators: %d: Timeout threshold in seconds. */
            return sprintf(__('timed out after %ds', 'comet-ai-says'), $timeout_seconds);
        }

        if (503 === $error_code || 'UNAVAILABLE' === $status) {
            return __('HTTP 503 high demand', 'comet-ai-says');
        }

        if (429 === $error_code || 'RESOURCE_EXHAUSTED' === $status) {
            return __('HTTP 429 quota limit', 'comet-ai-says');
        }

        if (404 === $error_code || 'NOT_FOUND' === $status) {
            return __('HTTP 404 model unavailable', 'comet-ai-says');
        }

        if ($error_code > 0) {
            return sprintf('HTTP %d', $error_code);
        }

        return __('request failed', 'comet-ai-says');
    }

    /**
     * Return the token-limit parameter expected by the given OpenAI model.
     */
    public static function get_openai_token_param(string $model): string
    {
        $m = strtolower(trim($model));

        if (
            0 === strpos($m, 'gpt-3.5') ||
            0 === strpos($m, 'gpt-4-turbo') ||
            'gpt-4' === $m
        ) {
            return 'max_tokens';
        }

        return 'max_completion_tokens';
    }

    /**
     * Determine whether the selected OpenAI model accepts base64 vision inputs.
     */
    public static function supports_openai_vision(string $model): bool
    {
        $m = strtolower(trim($model));

        if (
            0 === strpos($m, 'gpt-3.5') ||
            0 === strpos($m, 'o1-mini') ||
            0 === strpos($m, 'o1-preview')
        ) {
            return false;
        }

        return true;
    }

    /**
     * Extract generated non-thought text from a Gemini generateContent response payload.
     */
    private function extract_gemini_text(array $body): string
    {
        if (!isset($body['candidates'][0]['content']['parts']) || !is_array($body['candidates'][0]['content']['parts'])) {
            return '';
        }

        $output_text = '';
        foreach ($body['candidates'][0]['content']['parts'] as $part) {
            if (isset($part['thought']) && true === $part['thought']) {
                continue;
            }
            if (isset($part['text'])) {
                $output_text .= $part['text'];
            }
        }

        return trim($output_text);
    }

    /**
     * Resilient HTTP POST with fast retry strictly for DNS/socket setup blips (never retries timeouts).
     */
    private function safe_remote_post(string $url, array $args, int $max_retries = 2)
    {
        // Enforce IPv4 on Windows to prevent IPv6 DNS resolution drops (cURL error 6)
        $hook_callback = function (&$handle, $r, $target_url) use ($url) {
            if (is_resource($handle) || (is_object($handle) && $handle instanceof \CurlHandle)) {
                if (defined('CURLOPT_IPRESOLVE') && defined('CURL_IPRESOLVE_V4')) {
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt
                    curl_setopt($handle, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
                }
            }
        };

        add_action('http_api_curl', $hook_callback, 10, 3);

        $attempt  = 0;
        $response = null;

        while ($attempt <= $max_retries) {
            $attempt++;
            $response = wp_remote_post($url, $args);

            if (!is_wp_error($response)) {
                break;
            }

            $error_message = $response->get_error_message();

            // Never retry cURL error 28 timeouts; escalate immediately to fallback cascade or fail fast.
            $is_timeout = (
                false !== strpos($error_message, 'cURL error 28') ||
                false !== stripos($error_message, 'timed out')
            );
            if ($is_timeout) {
                $this->log_debug("Request timed out ({$error_message}). Skipping transport retry.");
                break;
            }

            $is_fast_transient = (
                false !== strpos($error_message, 'cURL error 6') ||
                false !== stripos($error_message, 'Could not resolve host') ||
                false !== stripos($error_message, 'Connection reset') ||
                false !== stripos($error_message, 'SSL connect error') ||
                false !== stripos($error_message, 'Empty reply')
            );

            if ($is_fast_transient && $attempt <= $max_retries) {
                $this->log_debug("Fast transient network error ({$error_message}). Retrying attempt {$attempt}/{$max_retries}...");
                usleep(250000); // 250ms
                continue;
            }

            break;
        }

        remove_action('http_api_curl', $hook_callback, 10);

        return $response;
    }

    /**
     * Execute Gemini API call with multimodal support, thinking optimization, and bounded fallbacks.
     */
    private function call_gemini_api(string $prompt, ?int $product_id = null)
    {
        $raw_model    = Config::get_option(Config::KEY_GEMINI_MODEL, 'gemini-3.6-flash');
        $gemini_model = Config::normalize_gemini_model($raw_model);
        $max_tokens   = (int) Config::get_option(Config::KEY_MAX_TOKENS, 1500);

        $this->last_used_model      = $gemini_model;
        $this->last_used_fallback   = false;
        $this->last_primary_model   = $gemini_model;
        $this->last_fallback_reason = '';

        $max_exec = function_exists('ini_get') ? (int) ini_get('max_execution_time') : 0;
        $budget   = ($max_exec > 0) ? min(55.0, max(18.0, (float) $max_exec - 2.0)) : 55.0;
        $deadline = microtime(true) + $budget;

        $api_version = 'v1beta';
        // phpcs:ignore PluginCheck.CodeAnalysis.AIProvider.DirectIntegration
        $api_url    = "https://generativelanguage.googleapis.com/{$api_version}/models/{$gemini_model}:generateContent?key=" . $this->api_key;
        $parts      = [['text' => $prompt]];
        $image_data = null;

        if ($product_id && get_post_thumbnail_id($product_id)) {
            $prepared = $this->prepare_image_data($product_id);
            if (is_array($prepared) && !empty($prepared['base64'])) {
                $image_data = $prepared;
                $parts[]    = [
                    'inline_data' => [
                        'mime_type' => $image_data['mime_type'],
                        'data'      => $image_data['base64'],
                    ],
                ];
            }
        }

        // Circuit breaker: If this model hit a 429 quota exhaustion recently, skip straight to fallback
        // so users and bulk batches don't waste time waiting for a known-exhausted upstream endpoint.
        $quota_block = get_transient('wpcmt_aisays_quota_block_' . sanitize_key($gemini_model));
        if (!empty($quota_block) && !empty(self::get_gemini_fallback_models($gemini_model))) {
            $this->log_debug("Gemini Quota Circuit Breaker Active | Model: {$gemini_model} | Bypassing primary attempt.");
            $this->last_fallback_reason = __('HTTP 429 quota limit (active)', 'comet-ai-says');
            $candidate_fallbacks        = self::get_gemini_fallback_models($gemini_model);
            foreach ($candidate_fallbacks as $candidate) {
                $remaining = (int) floor($deadline - microtime(true));
                if ($remaining < 5) {
                    break;
                }
                $fb_error = '';
                $fallback = $this->fallback_gemini_api($prompt, $image_data, $candidate, min(20, $remaining), $fb_error);
                if (is_string($fallback) && '' !== $fallback) {
                    $this->last_used_model    = $candidate;
                    $this->last_used_fallback = true;
                    return $fallback;
                }
            }
        }

        $generation_config = ['maxOutputTokens' => $max_tokens];
        $thinking_config   = self::get_gemini_thinking_config($gemini_model);
        if (!empty($thinking_config)) {
            $generation_config['thinkingConfig'] = $thinking_config;
        }

        $primary_timeout = self::get_gemini_primary_timeout($gemini_model);

        $request_body = [
            'contents'         => [['parts' => $parts]],
            'generationConfig' => $generation_config,
        ];

        $response = $this->safe_remote_post($api_url, [
            'headers' => ['Content-Type' => 'application/json'],
            'body'    => wp_json_encode($request_body),
            'timeout' => $primary_timeout,
        ]);

        $is_wp_err       = is_wp_error($response);
        $primary_err_msg = $is_wp_err ? $response->get_error_message() : '';

        // Total DNS failure cannot be salvaged by switching models on the same host.
        if ($is_wp_err && (false !== strpos($primary_err_msg, 'cURL error 6') || false !== stripos($primary_err_msg, 'Could not resolve host'))) {
            return 'Network Error: ' . $primary_err_msg;
        }

        $response_code = $is_wp_err ? 0 : (int) wp_remote_retrieve_response_code($response);
        $body          = $is_wp_err ? [] : (json_decode(wp_remote_retrieve_body($response), true) ?: []);

        if (!$is_wp_err && 200 === $response_code) {
            delete_transient('wpcmt_aisays_quota_block_' . sanitize_key($gemini_model));
            $output_text = $this->extract_gemini_text($body);
            if (!empty($output_text)) {
                return $output_text;
            }

            if (isset($body['candidates'][0]['finishReason']) && 'STOP' !== $body['candidates'][0]['finishReason']) {
                return sprintf(
                    'AI Error: Generation halted with reason: %s (model %s)',
                    esc_html($body['candidates'][0]['finishReason']),
                    esc_html($gemini_model)
                );
            }
        }

        $error         = is_array($body['error'] ?? null) ? $body['error'] : [];
        $error_code    = $is_wp_err ? 0 : (int) ($error['code'] ?? $response_code);
        $error_message = $is_wp_err ? $primary_err_msg : (string) ($error['message'] ?? sprintf('HTTP %d with empty response body', $response_code));
        $status        = $is_wp_err ? 'TIMEOUT' : (string) ($error['status'] ?? '');

        // Retry once without thinkingConfig if the model rejects thinkingConfig syntax.
        if (400 === $error_code && isset($generation_config['thinkingConfig']) && false !== stripos($error_message, 'thinking')) {
            $this->log_debug("Gemini {$gemini_model} rejected thinkingConfig ({$error_message}). Retrying without thinkingConfig.");
            unset($generation_config['thinkingConfig']);
            $retry_timeout = max(10, min($primary_timeout, (int) floor($deadline - microtime(true))));
            $retry_res     = $this->safe_remote_post($api_url, [
                'headers' => ['Content-Type' => 'application/json'],
                'body'    => wp_json_encode([
                    'contents'         => [['parts' => $parts]],
                    'generationConfig' => $generation_config,
                ]),
                'timeout' => $retry_timeout,
            ]);
            if (!is_wp_error($retry_res) && 200 === (int) wp_remote_retrieve_response_code($retry_res)) {
                $retry_body = json_decode(wp_remote_retrieve_body($retry_res), true) ?: [];
                $retry_text = $this->extract_gemini_text($retry_body);
                if (!empty($retry_text)) {
                    return $retry_text;
                }
            } elseif (!is_wp_error($retry_res)) {
                $response_code = (int) wp_remote_retrieve_response_code($retry_res);
                $body          = json_decode(wp_remote_retrieve_body($retry_res), true) ?: [];
                $error         = is_array($body['error'] ?? null) ? $body['error'] : [];
                $error_code    = (int) ($error['code'] ?? $response_code);
                $error_message = (string) ($error['message'] ?? sprintf('HTTP %d', $response_code));
                $status        = (string) ($error['status'] ?? '');
            } else {
                $is_wp_err     = true;
                $error_code    = 0;
                $error_message = $retry_res->get_error_message();
                $status        = 'TIMEOUT';
            }
        }

        // Automatic recovery: If Gemini rejects the image (400 INVALID_ARGUMENT), retry text-only.
        if (!$is_wp_err && 400 === $error_code && count($parts) > 1 && (false !== stripos($error_message, 'image') || 'INVALID_ARGUMENT' === $status)) {
            $this->log_debug("Gemini multimodal image error ({$error_message}). Automatically recovering with text-only payload.");
            $retry_timeout = max(10, min(30, (int) floor($deadline - microtime(true))));
            $text_body     = [
                'contents'         => [['parts' => [['text' => $prompt]]]],
                'generationConfig' => $generation_config,
            ];
            $retry_res = $this->safe_remote_post($api_url, [
                'headers' => ['Content-Type' => 'application/json'],
                'body'    => wp_json_encode($text_body),
                'timeout' => $retry_timeout,
            ]);
            if (!is_wp_error($retry_res) && 200 === (int) wp_remote_retrieve_response_code($retry_res)) {
                $retry_body = json_decode(wp_remote_retrieve_body($retry_res), true) ?: [];
                $retry_text = $this->extract_gemini_text($retry_body);
                if (!empty($retry_text)) {
                    return $retry_text;
                }
            } elseif (is_wp_error($retry_res)) {
                $is_wp_err     = true;
                $error_code    = 0;
                $error_message = $retry_res->get_error_message();
                $status        = 'TIMEOUT';
            } else {
                $response_code = (int) wp_remote_retrieve_response_code($retry_res);
                $body          = json_decode(wp_remote_retrieve_body($retry_res), true) ?: [];
                $error         = is_array($body['error'] ?? null) ? $body['error'] : [];
                $error_code    = (int) ($error['code'] ?? $response_code);
                $error_message = (string) ($error['message'] ?? sprintf('HTTP %d', $response_code));
                $status        = (string) ($error['status'] ?? '');
            }
        }

        // Fallback cascade triggers on timeouts, quota exhaustion, transient outages, or retired model 404s.
        $should_fallback = (
            $is_wp_err ||
            in_array($error_code, [404, 429, 500, 502, 503, 504], true) ||
            in_array($status, ['RESOURCE_EXHAUSTED', 'UNAVAILABLE', 'NOT_FOUND', 'INTERNAL', 'DEADLINE_EXCEEDED'], true)
        );

        if ($should_fallback) {
            $primary_reason             = $is_wp_err ? $error_message : trim("HTTP {$error_code} {$status}: {$error_message}");
            $this->last_fallback_reason = self::format_fallback_reason($error_code, $status, $error_message, $is_wp_err, $primary_timeout);
            $this->log_debug("Gemini Fallback Trigger | Model: {$gemini_model} | {$primary_reason}");

            if (429 === $error_code || 'RESOURCE_EXHAUSTED' === $status) {
                $block_msg = !empty($error['message']) ? (string) $error['message'] : $error_message;
                set_transient('wpcmt_aisays_quota_block_' . sanitize_key($gemini_model), substr($block_msg, 0, 320), 2 * HOUR_IN_SECONDS);
            }

            $attempt_notes       = [];
            $candidate_fallbacks = self::get_gemini_fallback_models($gemini_model);

            foreach ($candidate_fallbacks as $candidate) {
                $remaining = (int) floor($deadline - microtime(true));
                if ($remaining < 5) {
                    $attempt_notes[] = "{$candidate}: skipped (time budget reached)";
                    break;
                }

                $fb_timeout = min(20, $remaining);
                $fb_error   = '';
                $fallback   = $this->fallback_gemini_api($prompt, $image_data, $candidate, $fb_timeout, $fb_error);

                if (is_string($fallback) && '' !== $fallback) {
                    $this->last_used_model    = $candidate;
                    $this->last_used_fallback = true;
                    return $fallback;
                }

                if ('' !== $fb_error) {
                    $attempt_notes[] = "{$candidate}: {$fb_error}";
                }
            }

            $attempts_suffix = !empty($attempt_notes)
                ? ' [Fallbacks tried: ' . implode('; ', $attempt_notes) . ']'
                : '';

            if ($is_wp_err) {
                return sprintf(
                    'Network Error: %1$s failed (%2$s).%3$s',
                    esc_html($gemini_model),
                    esc_html($error_message),
                    esc_html($attempts_suffix)
                );
            }

            if (503 === $error_code || 'UNAVAILABLE' === $status) {
                return 'AI Service Unavailable: ' . sprintf(
                    /* translators: 1: Model ID, 2: Upstream error message, 3: Fallback attempt summary. */
                    esc_html__('Model %1$s is temporarily experiencing high demand (%2$s).%3$s', 'comet-ai-says'),
                    esc_html($gemini_model),
                    esc_html(substr($error_message, 0, 140)),
                    esc_html($attempts_suffix)
                );
            }

            if (429 === $error_code || 'RESOURCE_EXHAUSTED' === $status) {
                return 'AI Quota Error: ' . sprintf(
                    /* translators: 1: Model ID, 2: Upstream error message, 3: Fallback attempt summary. */
                    esc_html__('Quota exceeded for %1$s (%2$s). Try Gemini 3.6 Flash or Gemini 3.5 Flash-Lite in Settings.%3$s', 'comet-ai-says'),
                    esc_html($gemini_model),
                    esc_html(substr($error_message, 0, 140)),
                    esc_html($attempts_suffix)
                );
            }

            return sprintf(
                'AI Error (%d - %s) for model %s: %s%s',
                $error_code,
                esc_html($status),
                esc_html($gemini_model),
                esc_html($error_message),
                esc_html($attempts_suffix)
            );
        }

        return sprintf(
            'AI Error (%d - %s) for model %s: %s',
            $error_code,
            esc_html($status),
            esc_html($gemini_model),
            esc_html($error_message)
        );
    }

    /**
     * Fallback to fast, resilient Gemini Flash when the primary model times out or hits limits.
     *
     * @param array|null $image_data Pre-encoded image payload from primary attempt, or null for text-only.
     * @return string|false
     */
    private function fallback_gemini_api(
        string $prompt,
        ?array $image_data = null,
        string $fallback_model = 'gemini-3.6-flash',
        int $timeout = 20,
        string &$error_out = ''
    ) {
        // phpcs:ignore PluginCheck.CodeAnalysis.AIProvider.DirectIntegration
        $api_url    = "https://generativelanguage.googleapis.com/v1beta/models/{$fallback_model}:generateContent?key=" . $this->api_key;
        $max_tokens = (int) Config::get_option(Config::KEY_MAX_TOKENS, 1500);

        $parts = [['text' => $prompt]];
        if (is_array($image_data) && !empty($image_data['base64'])) {
            $parts[] = [
                'inline_data' => [
                    'mime_type' => $image_data['mime_type'],
                    'data'      => $image_data['base64'],
                ],
            ];
        }

        $generation_config = ['maxOutputTokens' => $max_tokens];
        $thinking_config   = self::get_gemini_thinking_config($fallback_model);
        if (!empty($thinking_config)) {
            $generation_config['thinkingConfig'] = $thinking_config;
        }

        $response = $this->safe_remote_post($api_url, [
            'headers' => ['Content-Type' => 'application/json'],
            'body'    => wp_json_encode([
                'contents'         => [['parts' => $parts]],
                'generationConfig' => $generation_config,
            ]),
            'timeout' => $timeout,
        ]);

        if (is_wp_error($response)) {
            $error_out = substr($response->get_error_message(), 0, 120);
            return false;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true) ?: [];

        if (200 === $code) {
            $output_text = $this->extract_gemini_text($body);
            if (!empty($output_text)) {
                return $output_text;
            }
            $error_out = 'empty candidate (' . ($body['candidates'][0]['finishReason'] ?? 'unknown') . ')';
            return false;
        }

        $fallback_err = is_array($body['error'] ?? null) ? $body['error'] : [];
        $err_msg      = (string) ($fallback_err['message'] ?? "HTTP {$code}");
        $error_out    = "HTTP {$code} (" . substr($err_msg, 0, 100) . ')';

        // Retry without thinkingConfig or image if fallback rejects 400 payload
        if (400 === $code && (isset($generation_config['thinkingConfig']) || count($parts) > 1)) {
            $clean_config = ['maxOutputTokens' => $max_tokens];
            if (isset($generation_config['thinkingConfig']) && false === stripos($err_msg, 'thinking')) {
                $clean_config['thinkingConfig'] = $generation_config['thinkingConfig'];
            }
            $use_parts = count($parts) > 1 && (false !== stripos($err_msg, 'image') || 'INVALID_ARGUMENT' === ($fallback_err['status'] ?? ''))
                ? [['text' => $prompt]]
                : $parts;

            $retry_res = $this->safe_remote_post($api_url, [
                'headers' => ['Content-Type' => 'application/json'],
                'body'    => wp_json_encode([
                    'contents'         => [['parts' => $use_parts]],
                    'generationConfig' => $clean_config,
                ]),
                'timeout' => $timeout,
            ]);

            if (!is_wp_error($retry_res) && 200 === (int) wp_remote_retrieve_response_code($retry_res)) {
                $retry_body = json_decode(wp_remote_retrieve_body($retry_res), true) ?: [];
                $retry_text = $this->extract_gemini_text($retry_body);
                if (!empty($retry_text)) {
                    $error_out = '';
                    return $retry_text;
                }
            }
        }

        return false;
    }

    /**
     * Execute OpenAI API call with multimodal support and model-aware token limits.
     */
    private function call_openai_api(string $prompt, ?int $product_id = null)
    {
        // phpcs:ignore PluginCheck.CodeAnalysis.AIProvider.DirectIntegration
        $api_url    = 'https://api.openai.com/v1/chat/completions';
        $model      = Config::get_option(Config::KEY_OPENAI_MODEL, 'gpt-4o');
        $max_tokens = (int) Config::get_option(Config::KEY_MAX_TOKENS, 1500);

        $this->last_used_model      = $model;
        $this->last_used_fallback   = false;
        $this->last_primary_model   = $model;
        $this->last_fallback_reason = '';

        $supports_vision = self::supports_openai_vision($model);
        $use_image       = $supports_vision && $product_id && get_post_thumbnail_id($product_id);
        $image_data      = null;

        if ($use_image) {
            $image_data = $this->prepare_image_data($product_id);
            if (!$image_data) {
                $use_image = false;
            }
        }

        if ($use_image && $image_data) {
            $messages = [
                [
                    'role'    => 'user',
                    'content' => [
                        ['type' => 'text', 'text' => $prompt],
                        [
                            'type'      => 'image_url',
                            'image_url' => [
                                'url' => 'data:' . $image_data['mime_type'] . ';base64,' . $image_data['base64'],
                            ],
                        ],
                    ],
                ],
            ];
        } else {
            $messages = [
                [
                    'role'    => 'user',
                    'content' => $prompt,
                ],
            ];
        }

        $token_param = self::get_openai_token_param($model);
        $lower_model = strtolower($model);
        $is_reasoning = (
            0 === strpos($lower_model, 'gpt-5') ||
            0 === strpos($lower_model, 'o1') ||
            0 === strpos($lower_model, 'o3') ||
            0 === strpos($lower_model, 'o4')
        );
        $token_limit = ($is_reasoning && $max_tokens < 2000) ? 2000 : $max_tokens;

        $request_data = [
            'model'      => $model,
            'messages'   => $messages,
            $token_param => $token_limit,
        ];

        $response = $this->safe_remote_post($api_url, [
            'headers' => [
                'Content-Type'  => 'application/json',
                'Authorization' => 'Bearer ' . $this->api_key,
            ],
            'body'    => wp_json_encode($request_data),
            'timeout' => $is_reasoning ? 60 : 45,
        ]);

        if (is_wp_error($response)) {
            $this->log_debug('OpenAI API Error: ' . $response->get_error_message());
            return 'Network Error: ' . $response->get_error_message();
        }

        $response_code = (int) wp_remote_retrieve_response_code($response);
        $body          = json_decode(wp_remote_retrieve_body($response), true) ?: [];

        if (isset($body['choices'][0]['message']['content'])) {
            $content = trim((string) $body['choices'][0]['message']['content']);
            if (!empty($content)) {
                return $content;
            }
        }

        $finish_reason = $body['choices'][0]['finish_reason'] ?? '';
        if ('length' === $finish_reason) {
            return sprintf(
                'AI Error: Model %s reached the token limit before producing output. Please increase Max Response Tokens in Settings.',
                esc_html($model)
            );
        }

        $error_msg = (string) ($body['error']['message'] ?? "OpenAI API returned HTTP {$response_code} with an empty response.");

        // If OpenAI fails with an image error, automatically retry text-only
        if ($use_image && (false !== stripos($error_msg, 'image') || false !== stripos($error_msg, 'url'))) {
            $this->log_debug('OpenAI image error: ' . $error_msg . '. Retrying text-only.');
            $text_request = [
                'model'      => $model,
                'messages'   => [
                    [
                        'role'    => 'user',
                        'content' => $prompt,
                    ],
                ],
                $token_param => $token_limit,
            ];
            $retry_res = $this->safe_remote_post($api_url, [
                'headers' => [
                    'Content-Type'  => 'application/json',
                    'Authorization' => 'Bearer ' . $this->api_key,
                ],
                'body'    => wp_json_encode($text_request),
                'timeout' => $is_reasoning ? 60 : 45,
            ]);
            if (!is_wp_error($retry_res)) {
                $retry_body = json_decode(wp_remote_retrieve_body($retry_res), true) ?: [];
                if (isset($retry_body['choices'][0]['message']['content'])) {
                    $retry_content = trim((string) $retry_body['choices'][0]['message']['content']);
                    if (!empty($retry_content)) {
                        return $retry_content;
                    }
                }
            }
        }

        return sprintf(
            'AI Error (%d) for model %s: %s',
            $response_code,
            esc_html($model),
            esc_html($error_msg)
        );
    }

    /**
     * Detect real image MIME type from binary header magic bytes.
     */
    public static function detect_image_mime_from_binary(string $data): ?string
    {
        $len = strlen($data);
        if ($len < 12) {
            return null;
        }

        // JPEG: \xFF\xD8\xFF
        if ("\xFF\xD8\xFF" === substr($data, 0, 3)) {
            return 'image/jpeg';
        }

        // PNG: \x89PNG\r\n\x1a\n
        if ("\x89PNG\r\n\x1a\n" === substr($data, 0, 8)) {
            return 'image/png';
        }

        // GIF: GIF87a or GIF89a
        if ('GIF87a' === substr($data, 0, 6) || 'GIF89a' === substr($data, 0, 6)) {
            return 'image/gif';
        }

        // WebP: RIFF....WEBP
        if ('RIFF' === substr($data, 0, 4) && 'WEBP' === substr($data, 8, 4)) {
            return 'image/webp';
        }

        // ISOBMFF container check (AVIF / HEIC / HEIF)
        // Bytes 4-7 are 'ftyp'
        if ('ftyp' === substr($data, 4, 4)) {
            $major_brand = substr($data, 8, 4);
            if ('avif' === $major_brand || 'avis' === $major_brand) {
                return 'image/avif';
            }
            if (in_array($major_brand, ['heic', 'heix', 'hevc', 'heif', 'mif1', 'msf1'], true)) {
                return 'image/heic';
            }
        }

        return null;
    }

    /**
     * Select the optimal local image candidate for AI vision payloads.
     *
     * @param array<int, array<string, mixed>> $candidates
     * @return array<string, mixed>|null
     */
    public static function select_image_candidate(array $candidates, int $max_direct_bytes = 307200): ?array
    {
        if (empty($candidates)) {
            return null;
        }

        $native_mimes = ['image/jpeg', 'image/png', 'image/webp'];

        // Pass 1: Natively supported formats <= max_direct_bytes with >= 400px longest dimension (zero re-encode).
        $direct_matches = [];
        foreach ($candidates as $cand) {
            $mime   = strtolower((string) ($cand['mime'] ?? ''));
            $bytes  = (int) ($cand['bytes'] ?? 0);
            $maxdim = max((int) ($cand['width'] ?? 0), (int) ($cand['height'] ?? 0));

            if (
                in_array($mime, $native_mimes, true) &&
                $bytes > 0 &&
                $bytes <= $max_direct_bytes &&
                $maxdim >= 400
            ) {
                $direct_matches[] = $cand;
            }
        }

        if (!empty($direct_matches)) {
            usort($direct_matches, static function (array $a, array $b): int {
                $a_good = max((int) ($a['width'] ?? 0), (int) ($a['height'] ?? 0)) >= 600 ? 1 : 0;
                $b_good = max((int) ($b['width'] ?? 0), (int) ($b['height'] ?? 0)) >= 600 ? 1 : 0;
                if ($a_good !== $b_good) {
                    return $b_good <=> $a_good;
                }
                return ((int) ($a['bytes'] ?? 0)) <=> ((int) ($b['bytes'] ?? 0));
            });

            return $direct_matches[0];
        }

        // Pass 2: Smallest readable sub-size with >= 600px detail when conversion/downsampling is required (e.g. AVIF).
        $resize_matches = [];
        foreach ($candidates as $cand) {
            $bytes  = (int) ($cand['bytes'] ?? 0);
            $maxdim = max((int) ($cand['width'] ?? 0), (int) ($cand['height'] ?? 0));
            if ($bytes > 0 && $maxdim >= 600) {
                $resize_matches[] = $cand;
            }
        }

        if (!empty($resize_matches)) {
            usort($resize_matches, static function (array $a, array $b): int {
                return ((int) ($a['bytes'] ?? 0)) <=> ((int) ($b['bytes'] ?? 0));
            });

            return $resize_matches[0];
        }

        return $candidates[0];
    }

    /**
     * Prepare image base64 data for multimodal API calls.
     */
    private function prepare_image_data(int $product_id)
    {
        $featured_image_id = get_post_thumbnail_id($product_id);
        if (!$featured_image_id) {
            return false;
        }

        $local_path     = get_attached_file($featured_image_id);
        $chosen_path    = null;
        $raw_image_data = null;
        $mime_type      = null;

        // Collect pre-generated WordPress intermediate sizes + full original to avoid redundant resizing or encoding.
        if ($local_path) {
            $candidates = [];
            $base_mime  = (string) get_post_mime_type($featured_image_id);
            $meta       = wp_get_attachment_metadata($featured_image_id);
            $upload_dir = wp_get_upload_dir();
            $seen_paths = [];

            foreach (['woocommerce_single', 'medium_large', 'large', '1536x1536'] as $size_name) {
                $size_info = image_get_intermediate_size($featured_image_id, $size_name);
                if (!is_array($size_info)) {
                    continue;
                }

                $size_path = '';
                if (!empty($size_info['path']) && !empty($upload_dir['basedir'])) {
                    $size_path = trailingslashit($upload_dir['basedir']) . ltrim((string) $size_info['path'], '/\\');
                } elseif (!empty($size_info['file'])) {
                    $size_path = dirname($local_path) . '/' . basename((string) $size_info['file']);
                }

                if ($size_path && !isset($seen_paths[$size_path]) && file_exists($size_path) && is_readable($size_path)) {
                    $seen_paths[$size_path] = true;
                    $checked                = wp_check_filetype($size_path);
                    $candidates[]           = [
                        'path'        => $size_path,
                        'mime'        => (string) ($size_info['mime-type'] ?? ($checked['type'] ?: $base_mime)),
                        'width'       => (int) ($size_info['width'] ?? 0),
                        'height'      => (int) ($size_info['height'] ?? 0),
                        'bytes'       => (int) @filesize($size_path),
                        'is_original' => false,
                    ];
                }
            }

            if (!isset($seen_paths[$local_path]) && file_exists($local_path) && is_readable($local_path)) {
                $checked      = wp_check_filetype($local_path);
                $candidates[] = [
                    'path'        => $local_path,
                    'mime'        => $base_mime ?: (string) ($checked['type'] ?? ''),
                    'width'       => is_array($meta) ? (int) ($meta['width'] ?? 0) : 0,
                    'height'      => is_array($meta) ? (int) ($meta['height'] ?? 0) : 0,
                    'bytes'       => (int) @filesize($local_path),
                    'is_original' => true,
                ];
            }

            $selected = self::select_image_candidate($candidates);
            if (is_array($selected) && !empty($selected['path'])) {
                $chosen_path    = $selected['path'];
                $raw_image_data = @file_get_contents($chosen_path);
                $mime_type      = $selected['mime'] ?: $base_mime;
                if (empty($mime_type) && function_exists('mime_content_type')) {
                    $mime_type = @mime_content_type($chosen_path);
                }
            }
        }

        // Fallback to HTTP if local file not accessible on disk
        if (empty($raw_image_data)) {
            $chosen_path = null;
            $image_url   = wp_get_attachment_image_url($featured_image_id, 'large');
            if (!$image_url) {
                $image_url = wp_get_attachment_url($featured_image_id);
            }
            if (!$image_url) {
                return false;
            }

            $image_response = wp_remote_get($image_url, ['timeout' => 15]);
            if (is_wp_error($image_response) || 200 !== (int) wp_remote_retrieve_response_code($image_response)) {
                return false;
            }

            $raw_image_data = wp_remote_retrieve_body($image_response);
            $content_type   = wp_remote_retrieve_header($image_response, 'content-type');
            $mime_type      = $content_type ?: null;
        }

        if (empty($raw_image_data) || strlen($raw_image_data) < 12) {
            return false;
        }

        // Clean mime type (strip any parameters like ; charset=...)
        if (!empty($mime_type) && false !== strpos((string) $mime_type, ';')) {
            $parts     = explode(';', (string) $mime_type);
            $mime_type = trim($parts[0]);
        }
        $mime_type = strtolower((string) $mime_type);

        // Binary magic-byte sniffing (protects against mismatched DB metadata or headerless HTTP responses)
        $detected_mime = self::detect_image_mime_from_binary($raw_image_data);
        if ($detected_mime) {
            $mime_type = $detected_mime;
        }

        // Reject non-image responses (e.g. HTML 404/403 pages, SVG, text)
        if (empty($mime_type) || 0 !== strpos($mime_type, 'image/') || 'image/svg+xml' === $mime_type) {
            return false;
        }

        $active_path           = $chosen_path ?: $local_path;
        $file_ext              = $active_path ? strtolower(pathinfo($active_path, PATHINFO_EXTENSION)) : '';
        $is_avif               = ('avif' === $file_ext || 'image/avif' === $mime_type);
        $is_natively_supported = in_array($mime_type, ['image/jpeg', 'image/png', 'image/webp'], true);
        $needs_opt             = $is_avif || !$is_natively_supported || strlen($raw_image_data) > 300 * 1024;
        $image_data            = '';

        if ($needs_opt) {
            $source_file  = null;
            $cleanup_temp = false;

            if ($chosen_path && file_exists($chosen_path) && is_readable($chosen_path)) {
                $source_file = $chosen_path;
            } else {
                $temp_in = wp_tempnam('cmt_opt_in_');
                if ($temp_in && false !== @file_put_contents($temp_in, $raw_image_data)) {
                    $source_file  = $temp_in;
                    $cleanup_temp = true;
                }
            }

            if ($source_file) {
                try {
                    $editor = wp_get_image_editor($source_file);
                    if (!is_wp_error($editor)) {
                        $editor->resize(800, 800, false);
                        $editor->set_quality(80);
                        $temp_file = wp_tempnam('gemini_thumb_');
                        $saved     = $editor->save($temp_file, 'image/jpeg');

                        if (!is_wp_error($saved) && file_exists($saved['path'])) {
                            $image_data = @file_get_contents($saved['path']);
                            $mime_type  = 'image/jpeg';
                            wp_delete_file($saved['path']);
                            wp_delete_file($temp_file);
                        }
                    }
                } catch (\Throwable $e) {
                    $this->log_debug('Image optimization editor error: ' . $e->getMessage());
                }

                if ($cleanup_temp && file_exists($source_file)) {
                    wp_delete_file($source_file);
                }
            }
        }

        // If optimization succeeded, use the converted JPEG data
        if (!empty($image_data)) {
            return [
                'base64'    => base64_encode($image_data),
                'mime_type' => 'image/jpeg',
            ];
        }

        // If optimization was not needed, only send raw data if it is already a natively supported format
        // (JPEG, PNG, WebP) and under reasonable size (<= 4MB). Never send raw AVIF, BMP, or corrupted images!
        if ($is_natively_supported && strlen($raw_image_data) <= 4 * 1024 * 1024) {
            return [
                'base64'    => base64_encode($raw_image_data),
                'mime_type' => $mime_type,
            ];
        }

        // If it's an unsupported format (like AVIF) and couldn't be converted, omit the image
        // so description generation succeeds via text instead of crashing with 400 INVALID_ARGUMENT.
        return false;
    }

    /**
     * Trigger webhook notification upon generation/saving.
     */
    private function trigger_webhook_notification($product, string $description, string $event = 'ai_description_generated'): void
    {
        $webhook_url = Config::get_option(Config::KEY_WEBHOOK_URL, '');
        if (empty($webhook_url)) {
            return;
        }

        $payload = [
            'event'        => $event,
            'product_id'   => $product->get_id(),
            'product_name' => $product->get_name(),
            'product_sku'  => $product->get_sku(),
            'provider'     => $this->provider,
            'model'        => $this->get_last_used_model_name(),
            'language'     => get_post_meta($product->get_id(), '_wpcmt_aisays_language', true) ?: Config::get_option(Config::KEY_LANGUAGE, 'english'),
            'description'  => $description,
            'generated_at' => gmdate('c'),
            'site_url'     => get_site_url(),
            'post_url'     => get_edit_post_link($product->get_id(), 'raw'),
        ];

        wp_remote_post($webhook_url, [
            'headers' => ['Content-Type' => 'application/json'],
            'body'    => wp_json_encode($payload),
            'timeout' => 10,
        ]);
    }

    /**
     * Format a model slug into a human-readable display string.
     */
    public static function format_model_display_name(string $provider, string $model): string
    {
        if ('gemini' === $provider) {
            $formatted = str_replace(['gemini-', '-preview'], ['Gemini ', ''], $model);
            return ucwords(str_replace('-', ' ', $formatted));
        }

        $formatted = str_replace('gpt-', 'GPT-', $model);
        return ucwords(str_replace('-', ' ', $formatted));
    }

    /**
     * Get human-readable configured active model name.
     */
    public function get_current_model_name(): string
    {
        $provider = Config::get_option(Config::KEY_PROVIDER, 'gemini');
        $model    = ('gemini' === $provider)
            ? Config::get_option(Config::KEY_GEMINI_MODEL, 'gemini-3.6-flash')
            : Config::get_option(Config::KEY_OPENAI_MODEL, 'gpt-4o');

        return self::format_model_display_name($provider, (string) $model);
    }

    /**
     * Get human-readable name of the actual model that generated the last response (noting fallback if used).
     */
    public function get_last_used_model_name(): string
    {
        if (empty($this->last_used_model)) {
            return $this->get_current_model_name();
        }

        $provider = $this->provider ?: Config::get_option(Config::KEY_PROVIDER, 'gemini');
        $label    = self::format_model_display_name($provider, $this->last_used_model);

        if ($this->last_used_fallback) {
            if (!empty($this->last_primary_model) && !empty($this->last_fallback_reason)) {
                $primary_label = self::format_model_display_name($provider, $this->last_primary_model);
                /* translators: 1: Original selected model name, 2: Reason fallback triggered. */
                $label .= ' (' . sprintf(__('fallback: %1$s %2$s', 'comet-ai-says'), $primary_label, $this->last_fallback_reason) . ')';
            } else {
                $label .= ' (' . __('fallback', 'comet-ai-says') . ')';
            }
        }

        return $label;
    }

    /**
     * Strictly validate that a generated or submitted text is an actual valid description,
     * and NOT an error message, API failure, or empty stub.
     *
     * @param mixed $description
     * @return bool True if valid description, false if error/invalid.
     */
    public static function is_valid_description($description): bool
    {
        if (!is_string($description)) {
            return false;
        }

        $trimmed = trim(wp_strip_all_tags($description));

        // Substantive length check - real product descriptions are paragraphs, not single words or short error alerts
        if (mb_strlen($trimmed) < 25) {
            return false;
        }

        // Check if JSON error payload
        if (substr($trimmed, 0, 1) === '{' && substr($trimmed, -1) === '}') {
            $decoded = json_decode($trimmed, true);
            if (is_array($decoded) && (isset($decoded['error']) || isset($decoded['errors']) || isset($decoded['code']))) {
                return false;
            }
        }

        // Generic error prefix check (e.g. "Error:", "Fatal:", etc.)
        if (preg_match('/^(error|warning|fatal|exception)\s*[:\-]/i', $trimmed)) {
            return false;
        }

        // Case-insensitive check for known error markers
        $lower = strtolower($trimmed);
        $error_signatures = [
            'ai error',
            'network error',
            'ai quota error',
            'quota error',
            'ai service unavailable',
            'service unavailable',
            'gemini api error',
            'openai api error',
            'curl error',
            'could not resolve host',
            'operation timed out',
            'connection timed out',
            'resource_exhausted',
            'rate limit',
            'high demand',
            'spikes in demand',
            'check your api key',
            'invalid api key',
            'api key not valid',
            'api_key_invalid',
            'unauthorized',
            'permission denied',
            'temporarily unavailable',
            'error code:',
            'http error',
            'unknown gemini api error',
            'unknown openai api error',
        ];

        foreach ($error_signatures as $sig) {
            if (false !== strpos($lower, $sig)) {
                return false;
            }
        }

        return true;
    }

    /**
     * AJAX endpoint: Generate description.
     */
    public function generate_description_ajax(): void
    {
        check_ajax_referer('wpcmt_aisays_nonce', 'nonce');

        if (!current_user_can('edit_products')) {
            wp_send_json_error(esc_html__('Permission denied.', 'comet-ai-says'), 403);
        }

        if (empty($_POST['product_id'])) {
            wp_send_json_error(esc_html__('Product ID is required', 'comet-ai-says'));
        }

        $product_id = intval($_POST['product_id']);
        $product    = wc_get_product($product_id);

        if (!$product) {
            wp_send_json_error(esc_html__('Product not found', 'comet-ai-says'));
        }

        $description = $this->generate_description($product);

        if (self::is_valid_description($description)) {
            wp_send_json_success(['description' => $description]);
        } else {
            $error_msg = is_string($description) && !empty($description)
                ? $description
                : __('Check your API key and provider settings.', 'comet-ai-says');
            /* translators: %s: Error message details. */
            wp_send_json_error(sprintf(esc_html__('Failed to generate description: %s', 'comet-ai-says'), esc_html($error_msg)));
        }
    }

    /**
     * AJAX endpoint: Save description.
     */
    public function save_description_ajax(): void
    {
        check_ajax_referer('wpcmt_aisays_nonce', 'nonce');

        if (!current_user_can('edit_products')) {
            wp_send_json_error(esc_html__('Permission denied.', 'comet-ai-says'), 403);
        }

        if (empty($_POST['product_id']) || !isset($_POST['description'])) {
            wp_send_json_error(esc_html__('Missing required fields', 'comet-ai-says'));
        }

        $product_id  = intval($_POST['product_id']);
        $description = wp_kses_post(wp_unslash($_POST['description']));

        if (!self::is_valid_description($description)) {
            wp_send_json_error(esc_html__('Cannot save invalid content or error messages as an AI description.', 'comet-ai-says'));
        }

        update_post_meta($product_id, '_wpcmt_aisays_description', $description);

        $product = wc_get_product($product_id);
        if ($product) {
            $this->trigger_webhook_notification($product, $description, 'ai_description_saved');
        }

        wp_send_json_success(esc_html__('Description saved successfully', 'comet-ai-says'));
    }

    /**
     * AJAX endpoint: Get existing description.
     */
    public function get_description_ajax(): void
    {
        check_ajax_referer('wpcmt_aisays_nonce', 'nonce');

        if (!current_user_can('edit_products')) {
            wp_send_json_error(esc_html__('Permission denied.', 'comet-ai-says'), 403);
        }

        if (empty($_POST['product_id'])) {
            wp_send_json_error(esc_html__('Product ID is required', 'comet-ai-says'));
        }

        $product_id  = intval($_POST['product_id']);
        $description = get_post_meta($product_id, '_wpcmt_aisays_description', true);

        if (self::is_valid_description($description)) {
            wp_send_json_success(['description' => $description]);
        } else {
            wp_send_json_error(esc_html__('No AI description found', 'comet-ai-says'));
        }
    }

    /**
     * AJAX endpoint: Delete description.
     */
    public function delete_description_ajax(): void
    {
        check_ajax_referer('wpcmt_aisays_nonce', 'nonce');

        if (!current_user_can('edit_products')) {
            wp_send_json_error(esc_html__('Permission denied.', 'comet-ai-says'), 403);
        }

        if (empty($_POST['product_id'])) {
            wp_send_json_error(esc_html__('Product ID is required', 'comet-ai-says'));
        }

        $product_id = intval($_POST['product_id']);
        $product    = wc_get_product($product_id);

        if (!$product) {
            wp_send_json_error(esc_html__('Product not found', 'comet-ai-says'));
        }

        delete_post_meta($product_id, '_wpcmt_aisays_description');
        delete_post_meta($product_id, '_wpcmt_aisays_language');

        wp_send_json_success([
            'product_id'   => $product_id,
            'product_name' => $product->get_name(),
            /* translators: %s: Name of the product whose AI description was deleted. */
            'message'      => sprintf(esc_html__('AI description deleted for: %s', 'comet-ai-says'), $product->get_name()),
        ]);
    }

    /**
     * AJAX endpoint: Generate and save single description.
     */
    public static function generate_single_ajax(): void
    {
        check_ajax_referer('wpcmt_aisays_nonce', 'nonce');

        if (!current_user_can('edit_products')) {
            wp_send_json_error(esc_html__('Permission denied.', 'comet-ai-says'), 403);
        }

        if (empty($_POST['product_id'])) {
            wp_send_json_error(esc_html__('Product ID is required', 'comet-ai-says'));
        }

        $product_id = intval($_POST['product_id']);
        $product    = wc_get_product($product_id);

        if (!$product) {
            wp_send_json_error(esc_html__('Product not found', 'comet-ai-says'));
        }

        if (!empty($_POST['language'])) {
            $language = sanitize_text_field(wp_unslash($_POST['language']));
            update_post_meta($product_id, '_wpcmt_aisays_language', $language);
        }

        $description = self::generate_for_product($product);

        if (self::is_valid_description($description)) {
            update_post_meta($product_id, '_wpcmt_aisays_description', $description);

            $instance = self::get_instance();
            $instance->trigger_webhook_notification($product, $description, 'ai_description_generated');
            $model_name = $instance->get_last_used_model_name();

            wp_send_json_success([
                'product_id'   => $product_id,
                'product_name' => $product->get_name(),
                'description'  => $description,
                /* translators: 1: Name of the product, 2: AI model identifier. */
                'message'      => sprintf(esc_html__('AI description generated and saved for: %1$s via %2$s', 'comet-ai-says'), $product->get_name(), $model_name),
            ]);
        } else {
            $error_msg = is_string($description) && !empty($description)
                ? $description
                : __('Check your API key and provider settings.', 'comet-ai-says');
            /* translators: 1: Name of the product, 2: Error message details. */
            wp_send_json_error(sprintf(esc_html__('Failed to generate description for %1$s: %2$s', 'comet-ai-says'), $product->get_name(), esc_html($error_msg)));
        }
    }
}
