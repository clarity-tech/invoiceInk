<?php

namespace App\Mail\Templates;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerAction;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * Reduces an email body to the formatting the editor offers.
 *
 * Apply it after the template variables are filled in, so that a variable used
 * as a link address is checked with its real value.
 */
class EmailBodyFormatter
{
    private const PLAIN_ELEMENTS = [
        'p', 'br', 'div', 'hr', 'h2', 'h3', 'ul', 'li', 'blockquote', 'pre', 'code',
        'strong', 'b', 'em', 'i', 'u', 's',
    ];

    /** Removed together with their contents. Any other unlisted element keeps its contents. */
    private const DISCARDED_ELEMENTS = [
        'script', 'style', 'template', 'noscript', 'iframe', 'object', 'embed',
        'svg', 'math', 'textarea', 'select', 'title',
    ];

    public static function format(string $html): string
    {
        $config = (new HtmlSanitizerConfig)
            ->defaultAction(HtmlSanitizerAction::Block)
            ->withMaxInputLength(-1)
            ->allowLinkSchemes(['http', 'https', 'mailto', 'tel'])
            ->allowRelativeLinks()
            ->allowElement('a', ['href', 'target', 'rel'])
            ->allowElement('ol', ['start', 'type']);

        foreach (self::PLAIN_ELEMENTS as $element) {
            $config = $config->allowElement($element);
        }

        foreach (self::DISCARDED_ELEMENTS as $element) {
            $config = $config->dropElement($element);
        }

        return (new HtmlSanitizer($config))->sanitize($html);
    }
}
