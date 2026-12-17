<?php

declare(strict_types=1);

namespace App\Support\SiteTemplates;

use ParseError;

/** A template language file is `return [...]` of constant strings and numbers only: no interpolation, no calls. */
final class LangFileLint
{
    public static function isPlainArray(string $php): bool
    {
        try {
            $tokens = token_get_all($php, TOKEN_PARSE);
        } catch (ParseError) {
            return false;
        }

        $kept = [];
        foreach ($tokens as $token) {
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $kept[] = $token;
        }

        $values = array_map(static fn ($t): string => is_array($t) ? trim($t[1]) : $t, $kept);
        $text = implode(' ', array_filter($values, static fn (string $v): bool => $v !== ''));
        $text = preg_replace('/^<\?php (declare \( strict_types = 1 \) ; )?/', '<?php ', $text) ?? '';
        if (! str_starts_with($text, '<?php return [') || ! str_ends_with($text, '] ;')) {
            return false;
        }

        // Everything between the first `return` and the end: brackets, commas, arrows, signs and constants only.
        $end = count($kept) - 1;
        $start = null;
        foreach ($kept as $i => $token) {
            if (is_array($token) && $token[0] === T_RETURN) {
                $start = $i;
                break;
            }
        }
        if ($start === null || $kept[$end] !== ';') {
            return false;
        }
        for ($i = $start + 1; $i < $end; $i++) {
            $token = $kept[$i];
            if (is_array($token)) {
                $ok = in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_LNUMBER, T_DNUMBER, T_DOUBLE_ARROW], true)
                    || ($token[0] === T_STRING && in_array(strtolower($token[1]), ['true', 'false', 'null'], true));
            } else {
                $ok = in_array($token, ['[', ']', ',', '-'], true);
            }
            if (! $ok) {
                return false;
            }
        }

        return $kept[$start + 1] === '[' && $kept[$end - 1] === ']';
    }
}
