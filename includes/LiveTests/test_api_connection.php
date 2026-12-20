<?php

defined('ABSPATH') || exit;

use WpComet\AISays\AIGenerator;
use WpComet\AISays\Config;

return function (): array {
    $steps = [];
    $title = __('AI Provider Handshake & Latency', 'comet-ai-says');

    $provider = Config::get_option(Config::KEY_PROVIDER, 'gemini');
    /* translators: %s: AI provider name (e.g. GEMINI or OPENAI). */
    $steps[]  = sprintf(__('Checking configured provider: %s', 'comet-ai-says'), strtoupper($provider));

    if ('gemini' === $provider) {
        $api_key = Config::get_option(Config::KEY_GEMINI_KEY, '');
        $raw_model = Config::get_option(Config::KEY_GEMINI_MODEL, 'gemini-3.6-flash');
        $model     = Config::normalize_gemini_model($raw_model);

        if (empty($api_key)) {
            return [
                'status' => 'error',
                'title'  => $title,
                'steps'  => $steps,
                'result' => __('Gemini API key is not configured. Go to Settings to enter your key.', 'comet-ai-says'),
            ];
        }

        /* translators: %s: Model identifier. */
        $steps[] = sprintf(__('Connecting to Google Gemini API (model: %s)...', 'comet-ai-says'), $model);
        // phpcs:ignore PluginCheck.CodeAnalysis.AIProvider.DirectIntegration
        $url     = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key=" . $api_key;
        $gen_cfg = ['maxOutputTokens' => 20];
        $think   = AIGenerator::get_gemini_thinking_config($model);
        if (!empty($think)) {
            $gen_cfg['thinkingConfig'] = $think;
        }
        $body = [
            'contents'         => [['parts' => [['text' => 'Ping. Respond with Pong.']]]],
            'generationConfig' => $gen_cfg,
        ];

        $ping_timeout = (false !== strpos($model, 'pro') || false !== strpos($model, 'argon')) ? 20 : 12;
        $start        = microtime(true);
        $response     = wp_remote_post($url, [
            'headers' => ['Content-Type' => 'application/json'],
            'body'    => wp_json_encode($body),
            'timeout' => $ping_timeout,
        ]);
        $duration = round((microtime(true) - $start) * 1000, 1);

        $is_wp_err = is_wp_error($response);
        $err_text  = $is_wp_err ? $response->get_error_message() : '';
        $is_dns    = $is_wp_err && (false !== strpos($err_text, 'cURL error 6') || false !== stripos($err_text, 'Could not resolve host'));

        if ($is_dns) {
            return [
                'status' => 'error',
                'title'  => $title,
                'steps'  => $steps,
                /* translators: %s: Error message details. */
                'result' => sprintf(__('Connection failed: %s', 'comet-ai-says'), $err_text),
            ];
        }

        $code = $is_wp_err ? 0 : wp_remote_retrieve_response_code($response);
        $data = $is_wp_err ? [] : (json_decode(wp_remote_retrieve_body($response), true) ?: []);

        if (!$is_wp_err && 200 === $code) {
            $reply = trim($data['candidates'][0]['content']['parts'][0]['text'] ?? 'OK');
            /* translators: 1: Response latency in milliseconds, 2: Response text received. */
            $steps[] = sprintf(__('Handshake succeeded in %1$sms. Received: "%2$s"', 'comet-ai-says'), $duration, esc_html($reply));
            return [
                'status' => 'pass',
                'title'  => $title,
                'steps'  => $steps,
                /* translators: 1: Model name, 2: Latency in milliseconds. */
                'result' => sprintf(__('Connected successfully to Gemini %1$s (HTTP 200, %2$sms latency).', 'comet-ai-says'), $model, $duration),
            ];
        }

        if ($is_wp_err || in_array($code, [404, 429, 500, 502, 503, 504], true)) {
            $reason = $is_wp_err ? $err_text : "HTTP {$code}";
            /* translators: 1: Model name, 2: Failure reason or HTTP status. */
            $steps[] = sprintf(__('Primary model %1$s did not complete (%2$s). Checking fallback cascade...', 'comet-ai-says'), $model, $reason);
            foreach (AIGenerator::get_gemini_fallback_models($model) as $fb) {
                // phpcs:ignore PluginCheck.CodeAnalysis.AIProvider.DirectIntegration
                $fb_url     = "https://generativelanguage.googleapis.com/v1beta/models/{$fb}:generateContent?key=" . $api_key;
                $fb_gen_cfg = ['maxOutputTokens' => 20];
                $fb_think   = AIGenerator::get_gemini_thinking_config($fb);
                if (!empty($fb_think)) {
                    $fb_gen_cfg['thinkingConfig'] = $fb_think;
                }
                $fb_res = wp_remote_post($fb_url, [
                    'headers' => ['Content-Type' => 'application/json'],
                    'body'    => wp_json_encode([
                        'contents'         => [['parts' => [['text' => 'Ping. Respond with Pong.']]]],
                        'generationConfig' => $fb_gen_cfg,
                    ]),
                    'timeout' => 15,
                ]);
                if (!is_wp_error($fb_res) && 200 === wp_remote_retrieve_response_code($fb_res)) {
                    /* translators: %s: Fallback model name. */
                    $steps[] = sprintf(__('Fallback model %s responded with HTTP 200.', 'comet-ai-says'), $fb);
                    return [
                        'status' => 'warn',
                        'title'  => $title,
                        'steps'  => $steps,
                        /* translators: 1: Fallback model name, 2: Primary model name, 3: Failure reason. */
                        'result' => sprintf(__('Handshake succeeded via fallback %1$s. Primary %2$s failed (%3$s).', 'comet-ai-says'), $fb, $model, $reason),
                    ];
                }
            }
        }

        if ($is_wp_err) {
            return [
                'status' => 'error',
                'title'  => $title,
                'steps'  => $steps,
                /* translators: %s: Error message details. */
                'result' => sprintf(__('Connection failed: %s', 'comet-ai-says'), $err_text),
            ];
        }

        $err_msg = $data['error']['message'] ?? "HTTP {$code}";
        return [
            'status' => 'error',
            'title'  => $title,
            'steps'  => $steps,
            /* translators: 1: HTTP status code, 2: Error message. */
            'result' => sprintf(__('Gemini returned HTTP %1$d: %2$s', 'comet-ai-says'), $code, esc_html($err_msg)),
        ];
    } else {
        // OpenAI
        $api_key = Config::get_option(Config::KEY_OPENAI_KEY, '');
        $model   = Config::get_option(Config::KEY_OPENAI_MODEL, 'gpt-4o');

        if (empty($api_key)) {
            return [
                'status' => 'error',
                'title'  => $title,
                'steps'  => $steps,
                'result' => __('OpenAI API key is not configured. Go to Settings to enter your key.', 'comet-ai-says'),
            ];
        }

        /* translators: %s: Model identifier. */
        $steps[]     = sprintf(__('Connecting to OpenAI API (model: %s)...', 'comet-ai-says'), $model);
        // phpcs:ignore PluginCheck.CodeAnalysis.AIProvider.DirectIntegration
        $url         = 'https://api.openai.com/v1/chat/completions';
        $token_param = AIGenerator::get_openai_token_param($model);
        $token_limit = ('max_completion_tokens' === $token_param) ? 500 : 20;
        $body        = [
            'model'      => $model,
            'messages'   => [['role' => 'user', 'content' => 'Ping. Respond with Pong.']],
            $token_param => $token_limit,
        ];

        $start    = microtime(true);
        $response = wp_remote_post($url, [
            'headers' => [
                'Content-Type'  => 'application/json',
                'Authorization' => 'Bearer ' . $api_key,
            ],
            'body'    => wp_json_encode($body),
            'timeout' => 15,
        ]);
        $duration = round((microtime(true) - $start) * 1000, 1);

        if (is_wp_error($response)) {
            return [
                'status' => 'error',
                'title'  => $title,
                'steps'  => $steps,
                /* translators: %s: Error message details. */
                'result' => sprintf(__('Connection failed: %s', 'comet-ai-says'), $response->get_error_message()),
            ];
        }

        $code = wp_remote_retrieve_response_code($response);
        $data = json_decode(wp_remote_retrieve_body($response), true);

        if (200 === $code) {
            $reply = trim($data['choices'][0]['message']['content'] ?? 'OK');
            /* translators: 1: Response latency in milliseconds, 2: Response text received. */
            $steps[] = sprintf(__('Handshake succeeded in %1$sms. Received: "%2$s"', 'comet-ai-says'), $duration, esc_html($reply));
            return [
                'status' => 'pass',
                'title'  => $title,
                'steps'  => $steps,
                /* translators: 1: Model name, 2: Latency in milliseconds. */
                'result' => sprintf(__('Connected successfully to OpenAI %1$s (HTTP 200, %2$sms latency).', 'comet-ai-says'), $model, $duration),
            ];
        }

        $err_msg = $data['error']['message'] ?? "HTTP {$code}";
        return [
            'status' => 'error',
            'title'  => $title,
            'steps'  => $steps,
            /* translators: 1: HTTP status code, 2: Error message. */
            'result' => sprintf(__('OpenAI returned HTTP %1$d: %2$s', 'comet-ai-says'), $code, esc_html($err_msg)),
        ];
    }
};
