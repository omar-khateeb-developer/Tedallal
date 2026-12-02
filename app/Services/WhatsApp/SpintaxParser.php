<?php

declare(strict_types=1);

namespace App\Services\WhatsApp;

final class SpintaxParser
{
    /**
     * Resolve Spintax blocks ({Option A|Option B|Option C}) using cryptographically
     * secure randomness and interpolate optional placeholders ({{key}} or {key}).
     *
     * @param  array<string, string|int|float|null>  $variables
     */
    public static function parse(string $template, array $variables = []): string
    {
        $resolved = $template;

        foreach ($variables as $key => $value) {
            $strVal = (string) ($value ?? '');
            $resolved = str_replace(
                ['{{' . $key . '}}', '{' . $key . '}'],
                $strVal,
                $resolved
            );
        }

        $maxPasses = 8;
        while ($maxPasses-- > 0 && preg_match('/\{([^{}]*\|[^{}]*)\}/u', $resolved)) {
            $resolved = (string) preg_replace_callback(
                '/\{([^{}]*\|[^{}]*)\}/u',
                static function (array $matches): string {
                    $options = explode('|', $matches[1]);
                    $index = random_int(0, count($options) - 1);

                    return $options[$index];
                },
                $resolved
            );
        }

        return $resolved;
    }
}
