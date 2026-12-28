<?php

declare(strict_types=1);

namespace App\Agent\Enums;

/**
 * Supported laravel/ai drivers for Coach BYOK Provider Profiles (ADR 0008).
 */
enum AiProviderDriver: string
{
    case Gemini = 'gemini';
    case Anthropic = 'anthropic';
    case OpenAi = 'openai';
    case OpenRouter = 'openrouter';
    case Ollama = 'ollama';
    case OpenAiCompatible = 'openai-compatible';

    public function requiresApiKey(): bool
    {
        return match ($this) {
            self::Ollama, self::OpenAiCompatible => false,
            default => true,
        };
    }

    public function requiresBaseUrl(): bool
    {
        return match ($this) {
            self::Ollama, self::OpenAiCompatible => true,
            default => false,
        };
    }

    public function defaultInteractiveModel(): string
    {
        return match ($this) {
            self::Gemini => 'gemini-2.5-pro',
            self::Anthropic => 'claude-sonnet-4-5',
            self::OpenAi => 'gpt-4.1',
            self::OpenRouter => 'anthropic/claude-sonnet-4.5',
            self::Ollama => 'llama3.3',
            self::OpenAiCompatible => 'gpt-4.1',
        };
    }

    public function defaultBackgroundModel(): string
    {
        return match ($this) {
            self::Gemini => 'gemini-2.5-flash',
            self::Anthropic => 'claude-haiku-4-5',
            self::OpenAi => 'gpt-4.1-mini',
            self::OpenRouter => 'google/gemini-2.5-flash',
            self::Ollama => 'llama3.2',
            self::OpenAiCompatible => 'gpt-4.1-mini',
        };
    }
}
