<?php

namespace App\Support;

use HTMLPurifier;
use HTMLPurifier_Config;

class PostSanitizer
{
    /**
     * Clean the HTML content if it is present in the input.
     * Missing and non-string values are left for validation to handle.
     * The title is plain text and is stored as sent, so escape it wherever it is output as HTML.
     */
    public static function clean(array $input): array
    {
        $clean = [];

        if (is_string($input['content'] ?? null)) {
            $content = self::purifier()->purify($input['content']);

            // Emptied content is rejected by the "required" rule
            $clean['content'] = preg_match('/javascript:/i', $content) ? '' : $content;
        }

        return $clean;
    }

    private static function purifier(): HTMLPurifier
    {
        $config = HTMLPurifier_Config::createDefault();

        $config->set('HTML.Allowed', 'p,br,strong,em,i,u,ul,ol,li,blockquote,code,pre,h1,h2,h3,h4,h5,h6,a[href|title]');
        $config->set('HTML.ForbiddenElements', ['img', 'script', 'iframe', 'object', 'embed']);

        $config->set('URI.AllowedSchemes', ['http' => true, 'https' => true, 'mailto' => true]);
        $config->set('URI.DisableExternalResources', true);
        $config->set('URI.DisableResources', true);
        $config->set('AutoFormat.Linkify', false);
        $config->set('AutoFormat.RemoveEmpty', true);

        return new HTMLPurifier($config);
    }
}
