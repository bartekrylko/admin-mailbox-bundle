<?php

declare(strict_types=1);

namespace Bartekrylko\AdminMailboxBundle\Mailbox;

use Soundasleep\Html2Text;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerAction;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * HTML written in the editor, or quoted from a received mail, reduced to what every mail
 * program shows the same way: blocks, line breaks, bold, italics, lists, quotes and links.
 */
final class OutgoingHtml
{
    private const MAX_INPUT = 2_000_000;

    private const ALLOWED = ['div', 'p', 'br', 'b', 'strong', 'i', 'em', 'u', 's', 'strike', 'ul', 'ol', 'li', 'blockquote'];

    private const DROPPED = [
        'head', 'title', 'meta', 'link', 'style', 'script', 'template', 'noscript', 'iframe', 'frame', 'object', 'embed',
        'svg', 'math', 'img', 'picture', 'video', 'audio', 'source', 'canvas', 'map', 'form', 'input', 'button', 'select',
        'option', 'textarea',
    ];

    // Layout blocks of received mail become plain blocks, so their texts stay on separate lines.
    private const BLOCKS = [
        'table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th', 'caption', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'section',
        'article', 'header', 'footer', 'main', 'nav', 'aside', 'center', 'address', 'figure', 'figcaption', 'dl', 'dt',
        'dd', 'pre', 'hr',
    ];

    // Outlook ignores stylesheets, so the look of a quote travels on the element itself.
    private const QUOTE_STYLE = 'margin:0 0 0 .8ex;border-left:1px solid #cccccc;padding-left:1ex';

    private static ?HtmlSanitizer $sanitizer = null;

    public static function clean(string $html): string
    {
        return trim(self::sanitizer()->sanitize($html));
    }

    public static function fromReceived(string $html): string
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.$html, LIBXML_NOERROR);
        $body = $document->body;

        if (null === $body) {
            return '';
        }

        foreach (self::BLOCKS as $tag) {
            foreach (iterator_to_array($body->getElementsByTagName($tag)) as $element) {
                $div = $document->createElement('div');
                while (null !== $element->firstChild) {
                    $div->appendChild($element->firstChild);
                }
                $element->replaceWith($div);
            }
        }

        return self::clean($body->innerHTML);
    }

    public static function fromText(string $text): string
    {
        $lines = preg_split('/\R/', rtrim($text)) ?: [];

        return implode('', array_map(
            static fn (string $line): string => '' === trim($line) ? '<div><br></div>' : '<div>'.htmlspecialchars($line, ENT_QUOTES | ENT_HTML5).'</div>',
            $lines,
        ));
    }

    public static function text(string $html): string
    {
        return trim(Html2Text::convert($html, ['ignore_errors' => true]));
    }

    /**
     * The whole message: a cleaned body in a frame with the font, as webmail sends it.
     */
    public static function document(string $cleanBody): string
    {
        $body = str_replace('<blockquote>', '<blockquote style="'.self::QUOTE_STYLE.'">', $cleanBody);

        return '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>'
            .'<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.5">'.$body.'</div>'
            .'</body></html>';
    }

    private static function sanitizer(): HtmlSanitizer
    {
        if (null !== self::$sanitizer) {
            return self::$sanitizer;
        }

        $config = (new HtmlSanitizerConfig())
            ->defaultAction(HtmlSanitizerAction::Block)
            ->allowElement('a', ['href'])
            ->allowLinkSchemes(['http', 'https', 'mailto'])
            ->allowRelativeLinks(false)
            ->withMaxInputLength(self::MAX_INPUT);

        foreach (self::ALLOWED as $tag) {
            $config = $config->allowElement($tag);
        }
        foreach (self::DROPPED as $tag) {
            $config = $config->dropElement($tag);
        }

        return self::$sanitizer = new HtmlSanitizer($config);
    }
}
