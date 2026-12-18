<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\Editor;

use Pollora\HexaBlock\Core\Domain\Exceptions\UnreadableInnerBlocksTagException;

/**
 * The `<InnerBlocks />` tag a block view writes where its inner blocks go, whatever its engine (plain PHP, Blade...).
 *
 * On the page, the tag gives way to a `div` that holds the inner blocks' HTML. In the editor's preview, it gives way to
 * a marker that carries the same `div`'s attributes, already read, for the editor runtime (resources/js/block-editor.js)
 * to render that `div` around the editable blocks. The attributes of the tag are read here only, once for both places,
 * so the page and the editor get the same wrapper:
 *
 * - every attribute of the tag goes to the wrapper (`class`, `style`, `id`, `data-*`, `aria-*`...), its name
 *   lowercased and its value decoded, as an HTML parser reads it; quoted, unquoted or without a value; the first of
 *   two attributes of the same name wins;
 * - `className` is another name for `class`; an empty or missing class gives {@see self::DEFAULT_CLASS};
 * - the options of Gutenberg's inner blocks ({@see self::OPTIONS}: `allowedBlocks`, `template`, `templateLock`...)
 *   never go to the HTML: the editor hands them to `useInnerBlocksProps`;
 * - event handlers (`on*`), the names React reserves (`ref`, `key`, `children`, `dangerouslySetInnerHTML`, `is`) and
 *   names that are not valid attribute names are dropped on both sides.
 *
 * Gutenberg keeps a single list of inner blocks per block: the first tag receives them, any further tag is dropped. A
 * tag inside an HTML comment, or inside a `script`, `style`, `textarea` or `title` element, is text and is left alone.
 */
final class InnerBlocksTag
{
    /** Class of the wrapper when the tag names none. */
    public const string DEFAULT_CLASS = 'hexablock-inner-blocks';

    /** Attribute of the preview's marker, which holds the wrapper's attributes and the options, in JSON. */
    public const string SLOT_ATTRIBUTE = 'data-hexablock-slot';

    /** The attribute of the marker that carries the token of the preview. */
    public const string TOKEN_ATTRIBUTE = 'data-hexablock-token';

    /** The comment that opens a preview with a marker, followed by its token: `<!--hexablock-slot:TOKEN-->`. */
    public const string TOKEN_COMMENT = 'hexablock-slot:';

    /** Options of Gutenberg's inner blocks a tag may set, by attribute name (lowercased, as HTML reads it). */
    public const array OPTIONS = [
        'allowedblocks' => 'allowedBlocks',
        'defaultblock' => 'defaultBlock',
        'directinsert' => 'directInsert',
        'layout' => 'layout',
        'orientation' => 'orientation',
        'prioritizedinserterblocks' => 'prioritizedInserterBlocks',
        'renderappender' => 'renderAppender',
        'template' => 'template',
        'templateinsertupdatesselection' => 'templateInsertUpdatesSelection',
        'templatelock' => 'templateLock',
    ];

    /** Attribute names React reserves: never written on the wrapper, on either side. */
    private const array RESERVED = ['ref', 'key', 'children', 'dangerouslysetinnerhtml', 'is'];

    /** Elements whose content is raw text, where a tag is text too. */
    private const array RAW_TEXT = ['script', 'style', 'textarea', 'title'];

    /**
     * The tag at a given offset: `<InnerBlocks … />` or `<InnerBlocks …></InnerBlocks>`. A quoted attribute value may
     * hold a `>`. Possessive quantifiers only: a long value is read once, never backtracked.
     */
    private const string TAG = '/\G<InnerBlocks((?:[^>"\'\/]++|"[^"]*+"|\'[^\']*+\'|\/(?!>))*+)(?:\/>|>\s*+<\/InnerBlocks\s*+>)/i';

    /** One attribute: its name, then its value, double-quoted, single-quoted or unquoted, if any. */
    private const string ATTRIBUTE = '/([^\s"\'>\/=]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+)))?/';

    public static function isPresentIn(string $html): bool
    {
        $isPresent = false;

        self::each($html, static function () use (&$isPresent): string {
            $isPresent = true;

            return '';
        });

        return $isPresent;
    }

    /**
     * On the page: puts the inner blocks' HTML in the wrapper, where the first tag stands, and drops the other tags.
     */
    public static function replace(string $html, string $content): string
    {
        return self::each($html, static fn (string $attributes): string => sprintf(
            '<div%s>%s</div>',
            self::toHtml(self::read($attributes)['attributes']),
            $content,
        ));
    }

    /**
     * In the editor's preview: puts the marker of the editable inner blocks where the first tag stands, and drops the
     * other tags. The marker holds the wrapper's attributes and the options, as JSON in {@see self::SLOT_ATTRIBUTE}.
     *
     * The marker carries a random token, which a comment opening the preview repeats: the editor takes only the
     * marker that carries the token of that comment, so a view that prints untrusted HTML cannot forge one (with a
     * template of its choosing). Every other `<innerblocks` of the preview is neutralized as text.
     */
    public static function mark(string $html): string
    {
        $token = bin2hex(random_bytes(16));
        $marker = null;
        // Where the marker goes, until every other tag is neutralized: a string the view cannot guess.
        $placeholder = "\0hexablock-slot-".$token."\0";

        $marked = self::each($html, static function (string $attributes) use ($token, &$marker, $placeholder): string {
            $read = self::read($attributes);
            $json = json_encode(
                ['attributes' => (object) $read['attributes'], 'options' => (object) $read['options']],
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
            );
            $marker = sprintf('<InnerBlocks %s="%s" %s="%s"></InnerBlocks>', self::SLOT_ATTRIBUTE, self::escape((string) $json), self::TOKEN_ATTRIBUTE, $token);

            return $placeholder;
        });

        // Any other "<innerblocks" (malformed, in a comment, in an SVG style or title the browser reads as markup, or
        // a marker forged by the view) becomes text: the editor never takes it for the marker.
        $marked = str_ireplace('<innerblocks', '&lt;innerblocks', $marked);

        return $marker === null ? $marked : '<!--'.self::TOKEN_COMMENT.$token.'-->'.str_replace($placeholder, $marker, $marked);
    }

    /**
     * Reads the attributes of a tag: the wrapper's attributes, in the order of the tag with the class first, and the
     * options of the inner blocks, as written (the editor decodes JSON and booleans).
     *
     * @return array{attributes: array<string, string>, options: array<string, string>}
     */
    public static function read(string $attributes): array
    {
        if (preg_match_all(self::ATTRIBUTE, $attributes, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL) === false) {
            throw UnreadableInnerBlocksTagException::because(preg_last_error_msg());
        }

        $html = [];
        $options = [];

        foreach ($matches as $match) {
            $name = strtolower((string) $match[1]);
            $name = $name === 'classname' ? 'class' : $name;
            $value = html_entity_decode($match[2] ?? $match[3] ?? $match[4] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');

            if (isset(self::OPTIONS[$name])) {
                $options[self::OPTIONS[$name]] ??= $value;
            } elseif (self::isAllowed($name)) {
                $html[$name] ??= $value;
            }
        }

        $class = trim((string) preg_replace('/\s+/', ' ', $html['class'] ?? ''));
        unset($html['class']);

        return [
            'attributes' => ['class' => $class !== '' ? $class : self::DEFAULT_CLASS, ...$html],
            'options' => $options,
        ];
    }

    /**
     * Runs `$replace` on the attributes of the first tag outside comments and raw text, and drops the other tags.
     *
     * The HTML is scanned with strpos(), not with one regular expression over the whole view: a view may hold a style,
     * a script or a comment of several megabytes, where a lazy pattern runs out of PCRE's backtracking limit.
     *
     * @param  callable(string): string  $replace
     *
     * @throws UnreadableInnerBlocksTagException when PCRE fails on a tag
     */
    private static function each(string $html, callable $replace): string
    {
        $result = '';
        $copied = 0;
        $offset = 0;
        $isFirst = true;
        $length = strlen($html);

        while (($start = strpos($html, '<', $offset)) !== false) {
            $skipTo = self::skipped($html, $start, $length);

            if ($skipTo !== null) {
                $offset = $skipTo;

                continue;
            }

            if (substr_compare($html, 'innerblocks', $start + 1, 11, true) !== 0 || ! self::isBoundary($html, $start + 12)) {
                $offset = $start + 1;

                continue;
            }

            $found = preg_match(self::TAG, $html, $match, 0, $start);

            if ($found === false) {
                throw UnreadableInnerBlocksTagException::because(preg_last_error_msg());
            }

            if ($found === 0) {
                $offset = $start + 1;

                continue;
            }

            $result .= substr($html, $copied, $start - $copied).($isFirst ? $replace($match[1]) : '');
            $isFirst = false;
            $offset = $start + strlen($match[0]);
            $copied = $start + strlen($match[0]);
        }

        return $copied === 0 ? $html : $result.substr($html, $copied);
    }

    /**
     * Where a comment or a raw text element that starts at `$start` ends (the end of the HTML when it is not closed),
     * or null when none starts there.
     */
    private static function skipped(string $html, int $start, int $length): ?int
    {
        if (substr_compare($html, '<!--', $start, 4) === 0) {
            $end = strpos($html, '-->', $start + 4);

            return $end === false ? $length : $end + 3;
        }

        foreach (self::RAW_TEXT as $name) {
            $size = strlen($name);

            if (substr_compare($html, $name, $start + 1, $size, true) === 0 && self::isBoundary($html, $start + 1 + $size)) {
                $end = stripos($html, '</'.$name, $start + 1 + $size);

                if ($end === false) {
                    return $length;
                }

                $close = strpos($html, '>', $end);

                return $close === false ? $length : $close + 1;
            }
        }

        return null;
    }

    /**
     * Whether a tag name ends at `$offset`: a space, `/` or `>` follows it.
     */
    private static function isBoundary(string $html, int $offset): bool
    {
        return $offset < strlen($html) && strpbrk($html[$offset], " \t\n\r\f/>") !== false;
    }

    private static function isAllowed(string $name): bool
    {
        return preg_match('/^[a-z_:][a-z0-9_:.-]*\z/', $name) === 1
            && ! str_starts_with($name, 'on')
            && ! in_array($name, self::RESERVED, true);
    }

    /**
     * @param  array<string, string>  $attributes
     */
    private static function toHtml(array $attributes): string
    {
        $html = '';

        foreach ($attributes as $name => $value) {
            $html .= sprintf(' %s="%s"', $name, self::escape($value));
        }

        return $html;
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
