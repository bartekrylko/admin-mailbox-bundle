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

    private const ALLOWED = ['div', 'p', 'br', 'b', 'strong', 'i', 'em', 'u', 's', 'strike', 'ul', 'ol', 'li', 'blockquote', 'tbody', 'thead', 'tfoot', 'tr'];

    private const DROPPED = [
        'head', 'title', 'meta', 'link', 'style', 'script', 'template', 'noscript', 'iframe', 'frame', 'object', 'embed',
        'svg', 'math', 'img', 'picture', 'video', 'audio', 'source', 'canvas', 'map', 'form', 'input', 'button', 'select',
        'option', 'textarea',
    ];

    // Blocks of received mail become plain blocks, so their texts stay on separate lines. Tables stay:
    // Outlook draws them most reliably of all, and a price list must keep its columns.
    private const BLOCKS = [
        'caption', 'section', 'article', 'header', 'footer', 'main', 'nav', 'aside', 'center', 'address', 'figure',
        'figcaption', 'dl', 'dt', 'dd', 'pre', 'hr',
    ];

    private const HEADINGS = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'];

    private const BLOCK_LEVEL = ['div', 'p', 'ul', 'ol', 'li', 'blockquote', 'table', 'tbody', 'thead', 'tfoot', 'tr', 'td', 'th', 'br'];

    // Outlook draws with Word and ignores stylesheets: every look the mail needs is on the element.
    private const INLINE_STYLES = [
        '<blockquote>' => '<blockquote style="margin:0 0 0 6px;border-left:1px solid #cccccc;padding-left:8px">',
        '<ul>' => '<ul style="margin-top:0;margin-bottom:0">',
        '<ol>' => '<ol style="margin-top:0;margin-bottom:0">',
        '<p>' => '<p style="margin:0 0 1em 0">',
        '<td>' => '<td style="padding:2px 6px">',
        '<th>' => '<th style="padding:2px 6px">',
    ];

    private static ?HtmlSanitizer $sanitizer = null;

    public static function clean(string $html): string
    {
        // The editor keeps typed spaces as they are (white-space: pre-wrap); in a mail a second space would vanish.
        $html = str_replace("\u{200B}", '', trim(self::sanitizer()->sanitize($html)));

        return self::breakableSpaces((string) preg_replace('/ (?= )/', "\u{00A0}", $html));
    }

    public static function fromReceived(string $html): string
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.$html, LIBXML_NOERROR);
        $body = $document->body;

        if (null === $body) {
            return '';
        }

        // Line breaks of preformatted text would collapse once it is a plain block.
        $xpath = new \Dom\XPath($document);
        foreach (iterator_to_array($body->getElementsByTagName('pre')) as $pre) {
            foreach (iterator_to_array($xpath->query('.//text()', $pre)) as $text) {
                if (!$text instanceof \Dom\Text) {
                    continue;
                }
                $lines = explode("\n", $text->data);
                foreach ($lines as $i => $line) {
                    if ($i > 0) {
                        $text->before($document->createElement('br'));
                    }
                    $text->before($line);
                }
                $text->remove();
            }
        }

        // A picture is not carried (it may be a tracker); what it shows is, when it says so.
        foreach (iterator_to_array($body->getElementsByTagName('img')) as $image) {
            $alt = trim((string) $image->getAttribute('alt'));
            '' === $alt ? $image->remove() : $image->replaceWith('['.$alt.']');
        }

        // Line breaks and indents of the source are no text; the editor shows spaces as typed.
        foreach (iterator_to_array($xpath->query('//text()', $body)) as $text) {
            if ($text instanceof \Dom\Text) {
                $text->data = (string) preg_replace('/[ \t\r\n\f]+/', ' ', $text->data);
            }
        }

        foreach ([...self::BLOCKS, ...self::HEADINGS] as $tag) {
            foreach (iterator_to_array($body->getElementsByTagName($tag)) as $element) {
                $div = $document->createElement('div');
                $inner = \in_array($tag, self::HEADINGS, true) ? $div->appendChild($document->createElement('b')) : $div;
                while (null !== $element->firstChild) {
                    $inner->appendChild($element->firstChild);
                }
                $element->replaceWith($div);
            }
        }

        // A space between two blocks would show as an empty line in the editor, and not in the mail.
        foreach (iterator_to_array($xpath->query('//text()', $body)) as $text) {
            if ($text instanceof \Dom\Text && '' === trim($text->data)
                && (self::isBlock($text->previousSibling) || self::isBlock($text->nextSibling) || self::isBlock($text->parentNode, ['table', 'tbody', 'thead', 'tfoot', 'tr', 'ul', 'ol']))) {
                $text->remove();
            }
        }

        return self::clean($body->innerHTML);
    }

    /**
     * @param list<string> $tags
     */
    private static function isBlock(?\Dom\Node $node, array $tags = self::BLOCK_LEVEL): bool
    {
        return $node instanceof \Dom\Element && \in_array(strtolower($node->localName), $tags, true);
    }

    public static function fromText(string $text): string
    {
        $lines = preg_split('/\R/u', rtrim($text)) ?: [];

        return implode('', array_map(
            static fn (string $line): string => '' === trim($line) ? '<div><br></div>' : '<div>'.htmlspecialchars($line, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE).'</div>',
            $lines,
        ));
    }

    public static function text(string $html): string
    {
        return trim(Html2Text::convert($html, ['ignore_errors' => true]));
    }

    /**
     * The whole message: a cleaned body (no attributes but links) in a frame with the font, as webmail sends it.
     */
    public static function document(string $cleanBody): string
    {
        return '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>'
            .'<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px">'.strtr($cleanBody, self::INLINE_STYLES).'</div>'
            .'</body></html>';
    }

    /**
     * The editor types a space before formatting as a no-break space, which glues a whole line
     * into one word that Outlook never wraps. One between words becomes a plain space again;
     * runs of spaces and a lone space holding an empty line keep theirs.
     */
    private static function breakableSpaces(string $html): string
    {
        return (string) preg_replace_callback(
            '/(?<=(.))\x{00A0}(?=(.))/su',
            static fn (array $m): string => preg_match('/[\s\x{00A0}]/u', $m[1].$m[2]) || ('>' === $m[1] && '<' === $m[2]) ? "\u{00A0}" : ' ',
            $html,
        );
    }

    private static function sanitizer(): HtmlSanitizer
    {
        if (null !== self::$sanitizer) {
            return self::$sanitizer;
        }

        $config = (new HtmlSanitizerConfig())
            ->defaultAction(HtmlSanitizerAction::Block)
            ->allowElement('a', ['href'])
            ->allowElement('table', ['border', 'cellpadding', 'cellspacing'])
            ->allowElement('td', ['colspan', 'rowspan'])
            ->allowElement('th', ['colspan', 'rowspan'])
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
