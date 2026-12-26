<?php

use Illuminate\Support\Str;

if (! function_exists('__j')) {
    /**
     * Translate the given message and prepare it for using in JS.
     */
    function __j($key, $replace = [], $locale = null)
    {
        $text = __($key, $replace, $locale);

        return strtr($text, [
            '"' => '&quot;',
            "'" => '&#039;',
        ]);
    }

    /**
     * Translates and escapes the text for using in HTML.
     */
    function __h($key, $replace = [], $locale = null, $escape_replacements = false)
    {
        // Translation has to be found by the original text, so escape the translated text, not the key.
        $text = htmlspecialchars(__($key, [], $locale));

        // Replacements may contain HTML, so insert them after the text has been escaped.
        // Placeholders are the same as in \Illuminate\Translation\Translator::makeReplacements().
        $pairs = [];
        foreach ($replace as $name => $value) {
            if ($escape_replacements) {
                $value = htmlspecialchars($value);
            }
            $pairs[':'.Str::upper($name)] = Str::upper($value);
            $pairs[':'.Str::ucfirst($name)] = Str::ucfirst($value);
            $pairs[':'.$name] = $value;
        }

        return strtr($text, $pairs);
    }

    /**
     * Synonym in addition to e().
     */
    function __e($key, $replace = [], $locale = null, $escape_replacements = false)
    {
        return __h($key, $replace, $locale, $escape_replacements);
    }

    /**
     * Strips unsafe tags.
     */
    function safe_raw_html($text, $allowed_tags = [])
    {
        return \Helper::stripDangerousTags($text ?? '', $allowed_tags);
    }

    /**
     * Translates and strips unsafe tags.
     */
    function __safe_raw_html($key, $replace = [], $locale = null, $allowed_tags = [])
    {
        $text = __($key ?? '', $replace, $locale);

        return \Helper::stripDangerousTags($text, $allowed_tags);
    }
}