<?php

namespace WpComet\AISays\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WpComet\AISays\AIGenerator;
use WpComet\AISays\Config;

class ModelCompatibilityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Config::clear_cache();
        $GLOBALS['_wp_mock_options'] = [];
    }

    public function test_gemini_thinking_config_assigns_minimal_budget_to_verified_fast_models(): void
    {
        $this->assertSame(['thinkingLevel' => 'MINIMAL'], AIGenerator::get_gemini_thinking_config('gemini-3.6-flash'));
        $this->assertSame(['thinkingLevel' => 'MINIMAL'], AIGenerator::get_gemini_thinking_config('gemini-3.5-flash'));
        $this->assertSame(['thinkingLevel' => 'MINIMAL'], AIGenerator::get_gemini_thinking_config('gemini-flash-lite-latest'));
        $this->assertSame(['thinkingLevel' => 'MINIMAL'], AIGenerator::get_gemini_thinking_config('gemini-3.1-flash-lite'));
    }

    public function test_gemini_thinking_config_uses_zero_budget_for_25_flash_and_low_for_other_modern_models(): void
    {
        $this->assertSame(['thinkingBudget' => 0], AIGenerator::get_gemini_thinking_config('gemini-2.5-flash'));
        $this->assertSame(['thinkingLevel' => 'LOW'], AIGenerator::get_gemini_thinking_config('gemini-3.5-flash-lite'));
        $this->assertSame(['thinkingLevel' => 'LOW'], AIGenerator::get_gemini_thinking_config('gemini-3.8-flash'));
        $this->assertSame(['thinkingLevel' => 'LOW'], AIGenerator::get_gemini_thinking_config('gemini-3.7-flash'));
        $this->assertSame(['thinkingLevel' => 'LOW'], AIGenerator::get_gemini_thinking_config('gemini-4-argon'));
        $this->assertSame(['thinkingLevel' => 'LOW'], AIGenerator::get_gemini_thinking_config('gemini-3.1-pro-preview'));
        $this->assertSame(['thinkingLevel' => 'LOW'], AIGenerator::get_gemini_thinking_config('gemini-flash-latest'));
        $this->assertSame([], AIGenerator::get_gemini_thinking_config('custom-unknown-model'));
    }

    public function test_gemini_fallback_models_excludes_active_model_and_preserves_order(): void
    {
        $all = AIGenerator::get_gemini_fallback_models();
        $this->assertSame(['gemini-3.6-flash', 'gemini-3.5-flash', 'gemini-3.5-flash-lite'], $all);

        $filtered = AIGenerator::get_gemini_fallback_models('gemini-3.6-flash');
        $this->assertSame(['gemini-3.5-flash', 'gemini-3.5-flash-lite'], $filtered);
    }

    public function test_gemini_primary_timeout_and_fallback_reason_formatting(): void
    {
        $this->assertSame(12, AIGenerator::get_gemini_primary_timeout('gemini-3.8-flash'));
        $this->assertSame(12, AIGenerator::get_gemini_primary_timeout('gemini-3.7-flash'));
        $this->assertSame(12, AIGenerator::get_gemini_primary_timeout('gemini-3.6-flash'));
        $this->assertSame(25, AIGenerator::get_gemini_primary_timeout('gemini-4-argon'));
        $this->assertSame(25, AIGenerator::get_gemini_primary_timeout('gemini-3.1-pro-preview'));

        $this->assertSame(
            'timed out after 15s',
            AIGenerator::format_fallback_reason(0, 'TIMEOUT', 'cURL error 28: Operation timed out after 15000ms', true, 15)
        );
        $this->assertSame(
            'HTTP 503 high demand',
            AIGenerator::format_fallback_reason(503, 'UNAVAILABLE', 'This model is currently experiencing high demand.')
        );
        $this->assertSame(
            'HTTP 429 quota limit',
            AIGenerator::format_fallback_reason(429, 'RESOURCE_EXHAUSTED', 'Quota exceeded')
        );
        $this->assertSame(
            'HTTP 404 model unavailable',
            AIGenerator::format_fallback_reason(404, 'NOT_FOUND', 'Model not found')
        );
    }

    public function test_openai_token_parameter_and_vision_support(): void
    {
        $this->assertSame('max_completion_tokens', AIGenerator::get_openai_token_param('gpt-4o'));
        $this->assertSame('max_completion_tokens', AIGenerator::get_openai_token_param('gpt-5'));
        $this->assertSame('max_completion_tokens', AIGenerator::get_openai_token_param('gpt-5-mini'));
        $this->assertSame('max_completion_tokens', AIGenerator::get_openai_token_param('o4-mini'));
        $this->assertSame('max_completion_tokens', AIGenerator::get_openai_token_param('o1-mini'));
        $this->assertSame('max_tokens', AIGenerator::get_openai_token_param('gpt-4-turbo'));
        $this->assertSame('max_tokens', AIGenerator::get_openai_token_param('gpt-3.5-turbo'));

        $this->assertTrue(AIGenerator::supports_openai_vision('gpt-5'));
        $this->assertTrue(AIGenerator::supports_openai_vision('gpt-5-mini'));
        $this->assertTrue(AIGenerator::supports_openai_vision('o4-mini'));
        $this->assertTrue(AIGenerator::supports_openai_vision('gpt-4o'));
        $this->assertFalse(AIGenerator::supports_openai_vision('gpt-3.5-turbo'));
        $this->assertFalse(AIGenerator::supports_openai_vision('o1-mini'));
    }

    public function test_select_image_candidate_prefers_small_native_subsize_and_compact_avif_fallback(): void
    {
        $this->assertNull(AIGenerator::select_image_candidate([]));

        // Native JPEG sub-size <= 300KB and >= 600px is preferred over large original (skips GD resize)
        $nativePicked = AIGenerator::select_image_candidate([
            [
                'path' => '/tmp/prod-768x953.jpg',
                'mime' => 'image/jpeg',
                'width' => 768,
                'height' => 953,
                'bytes' => 54000,
                'is_original' => false,
            ],
            [
                'path' => '/tmp/prod-full.jpg',
                'mime' => 'image/jpeg',
                'width' => 2400,
                'height' => 2978,
                'bytes' => 920000,
                'is_original' => true,
            ],
        ]);
        $this->assertSame('/tmp/prod-768x953.jpg', $nativePicked['path']);

        // When only AVIF exists (requires conversion), pick smallest candidate >= 600px rather than huge full file
        $avifPicked = AIGenerator::select_image_candidate([
            [
                'path' => '/tmp/prod-1536.avif',
                'mime' => 'image/avif',
                'width' => 1536,
                'height' => 1900,
                'bytes' => 88000,
                'is_original' => false,
            ],
            [
                'path' => '/tmp/prod-768x953.avif',
                'mime' => 'image/avif',
                'width' => 768,
                'height' => 953,
                'bytes' => 22000,
                'is_original' => false,
            ],
            [
                'path' => '/tmp/prod-full.avif',
                'mime' => 'image/avif',
                'width' => 2200,
                'height' => 2700,
                'bytes' => 145000,
                'is_original' => true,
            ],
        ]);
        $this->assertSame('/tmp/prod-768x953.avif', $avifPicked['path']);
    }

    public function test_config_exposes_latest_gemini_and_openai_models_and_unified_custom_language(): void
    {
        $geminiModels = Config::get_gemini_models();
        $this->assertArrayHasKey('gemini-4-argon', $geminiModels);
        $this->assertArrayHasKey('gemini-flash-lite-latest', $geminiModels);
        $this->assertArrayHasKey('gemini-3.5-flash-lite', $geminiModels);

        $limits38 = Config::get_model_limits('gemini-3.8-flash');
        $this->assertSame(20, $limits38['rpd']);
        $this->assertSame(5, $limits38['rpm']);

        $limits36 = Config::get_model_limits('gemini-3.6-flash');
        $this->assertSame(1500, $limits36['rpd']);
        $this->assertSame(15, $limits36['rpm']);

        $openaiModels = Config::get_openai_models();
        $this->assertArrayHasKey('gpt-5', $openaiModels);
        $this->assertArrayHasKey('gpt-5-mini', $openaiModels);
        $this->assertArrayHasKey('o4-mini', $openaiModels);

        // Verify custom language resolves from unified wpcmt_aisays_settings dictionary
        Config::update_setting(Config::KEY_CUSTOM_LANGUAGE, 'Norwegian');
        $intro = Config::get_language_part('custom', 'intro');
        $this->assertStringContainsString('Norwegian', $intro);
    }
}

