<?php

declare(strict_types=1);

namespace Bartekrylko\AdminMailboxBundle\Mailbox;

/**
 * Document for showing a received HTML mail in a sandboxed iframe: no scripts
 * (sandbox) and no network at all (CSP). Pictures can only be data: URIs, so
 * the ones a reader asks for are fetched by the server and put inline.
 */
final class MailHtml
{
    private const HEAD = '<!doctype html><meta charset="utf-8">'
        .'<meta http-equiv="Content-Security-Policy" content="default-src \'none\'; style-src \'unsafe-inline\'; img-src data:">'
        .'<meta name="referrer" content="no-referrer"><base target="_blank">'
        .'<style>body{font-family:system-ui,sans-serif;color:#10221b;background:#fff;margin:12px;overflow-wrap:anywhere}img{max-width:100%}</style>';

    private const DROPPED = ['script', 'meta', 'base', 'link', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'template', 'portal'];

    private const PICTURE = '#^data:image/(?:png|jpe?g|gif|webp|bmp);base64,[a-z0-9+/=\s]+$#i';

    /** @var array<string,true> */
    private array $found = [];

    /**
     * @param array<string,string> $inline content id => data: URI of pictures sent inside the message
     * @param array<string,string> $remote address => data: URI of outside pictures fetched for the reader
     */
    private function __construct(private readonly array $inline, private readonly array $remote)
    {
    }

    /**
     * @param array<string,string> $inline
     * @param array<string,string> $remote
     *
     * @return array{document:string,remote:list<string>} "remote" lists every outside picture the mail refers to
     */
    public static function render(string $html, array $inline = [], array $remote = []): array
    {
        $renderer = new self($inline, $remote);
        $body = $renderer->clean($html);

        return ['document' => self::HEAD.$body, 'remote' => array_keys($renderer->found)];
    }

    /**
     * A plain text mail as HTML: everything escaped, web addresses clickable.
     */
    public static function fromText(string $text): string
    {
        $parts = preg_split('#(https?://[^\s<>"\']+[^\s<>"\'.,;:!?)\]])#i', $text, -1, \PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
        $html = '';
        foreach ($parts as $i => $part) {
            $escaped = htmlspecialchars($part, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
            $html .= 1 === $i % 2 ? '<a href="'.$escaped.'">'.$escaped.'</a>' : $escaped;
        }

        return '<div style="white-space:pre-wrap">'.$html.'</div>';
    }

    private function clean(string $html): string
    {
        // The text is UTF-8 by now; a charset named inside the mail would make the parser decode it again.
        $html = (string) preg_replace(['#<meta\b[^>]*>#i', '#<\?xml[^>]*>#i'], '', $html);
        if ('' === trim($html)) {
            return '';
        }

        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = $dom->loadHTML('<?xml encoding="UTF-8">'.$html, \LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (!$loaded || null === $dom->documentElement) {
            return '';
        }

        $elements = (new \DOMXPath($dom))->query('//*');
        if (false === $elements) {
            return '';
        }

        foreach (iterator_to_array($elements) as $element) {
            if (!$element instanceof \DOMElement) {
                continue;
            }

            $tag = strtolower($element->nodeName);

            if (\in_array($tag, self::DROPPED, true)) {
                $element->parentNode?->removeChild($element);
                continue;
            }

            foreach (iterator_to_array($element->attributes) as $attribute) {
                $this->attribute($element, $tag, $attribute);
            }

            if ('a' === $tag || 'area' === $tag) {
                $element->setAttribute('target', '_blank');
                $element->setAttribute('rel', 'noopener noreferrer');
            }

            if ('style' === $tag) {
                $css = $this->css($element->textContent);
                $element->textContent = '';
                $element->appendChild($dom->createTextNode($css));
            }
        }

        return (string) $dom->saveHTML($dom->documentElement);
    }

    private function attribute(\DOMElement $element, string $tag, \DOMAttr $attribute): void
    {
        $name = strtolower($attribute->nodeName);
        $value = $attribute->value;

        if (str_starts_with($name, 'on') || \in_array($name, ['srcset', 'ping', 'srcdoc', 'action', 'formaction', 'autofocus'], true)) {
            $element->removeAttributeNode($attribute);

            return;
        }

        if ('style' === $name) {
            $element->setAttribute($attribute->nodeName, $this->css($value));

            return;
        }

        if ('href' === $name || 'xlink:href' === $name) {
            $link = \in_array($tag, ['a', 'area'], true) ? self::link($value) : null;
            null === $link ? $element->removeAttributeNode($attribute) : $element->setAttribute($attribute->nodeName, $link);

            return;
        }

        if (\in_array($name, ['src', 'background', 'poster'], true)) {
            $picture = 'src' !== $name || \in_array($tag, ['img', 'input'], true) ? $this->picture($value) : null;
            null === $picture ? $element->removeAttributeNode($attribute) : $element->setAttribute($attribute->nodeName, $picture);
        }
    }

    /**
     * Only addresses that lead away from the panel: a relative one would resolve against it.
     */
    private static function link(string $value): ?string
    {
        $value = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', '', $value));

        if (str_starts_with($value, '//')) {
            return 'https:'.$value;
        }

        return str_starts_with($value, '#') || preg_match('#^(?:https?|mailto|tel):#i', $value) ? $value : null;
    }

    private function picture(string $value): ?string
    {
        $value = trim($value);

        if (0 === stripos($value, 'cid:')) {
            return $this->inline[rawurldecode(substr($value, 4))] ?? null;
        }

        if (preg_match(self::PICTURE, $value)) {
            return $value;
        }

        if (!preg_match('#^(?:https?:)?//#i', $value)) {
            return null;
        }

        $url = str_starts_with($value, '//') ? 'https:'.$value : $value;
        $this->found[$url] = true;

        return $this->remote[$url] ?? null;
    }

    private function css(string $css): string
    {
        return (string) preg_replace_callback(
            '/url\(\s*(?:"([^"]*)"|\'([^\']*)\'|([^)]*?))\s*\)/i',
            function (array $m): string {
                $picture = $this->picture($m[1] ?: (($m[2] ?? '') ?: ($m[3] ?? '')));

                return null === $picture ? 'none' : 'url("'.preg_replace('/\s+/', '', $picture).'")';
            },
            $css
        );
    }
}
