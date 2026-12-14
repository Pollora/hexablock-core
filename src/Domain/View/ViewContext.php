<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Domain\View;

use Pollora\HexaBlock\Core\Domain\Exceptions\InvalidViewVariableException;

/**
 * What a block view receives. Every engine exposes the same variables:
 *
 * - `$attributes`: the attributes of the block, defaults applied;
 * - `$content`: the inner content (inner blocks) already rendered;
 * - `$block`: the `WP_Block` instance, or null when there is none;
 * - `$isPreview`: true when the view renders in the block editor;
 * - one variable per key of `$context`, the block-specific data (a query, a menu...).
 */
final readonly class ViewContext
{
    /** The variables every view receives, which the block-specific context cannot replace. */
    public const array RESERVED = ['attributes', 'content', 'block', 'isPreview', 'this'];

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $context  block-specific variables, keyed by variable name
     *
     * @throws InvalidViewVariableException when a key of the context is not a usable variable name
     */
    public function __construct(
        public array $attributes = [],
        public string $content = '',
        public ?object $block = null,
        public bool $isPreview = false,
        public array $context = [],
    ) {
        foreach (array_keys($context) as $name) {
            self::assertVariableName($name);
        }
    }

    /**
     * The variables of the view, by name.
     *
     * @return array<string, mixed>
     */
    public function variables(): array
    {
        return [
            ...$this->context,
            'attributes' => $this->attributes,
            'content' => $this->content,
            'block' => $this->block,
            'isPreview' => $this->isPreview,
        ];
    }

    private static function assertVariableName(int|string $name): void
    {
        $name = (string) $name;

        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*\z/', $name) !== 1) {
            throw InvalidViewVariableException::notAName($name);
        }

        if (in_array($name, self::RESERVED, true)) {
            throw InvalidViewVariableException::reserved($name);
        }

        if (str_starts_with($name, '__')) {
            throw InvalidViewVariableException::internal($name);
        }
    }
}
