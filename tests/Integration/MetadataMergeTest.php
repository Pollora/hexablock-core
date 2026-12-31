<?php

declare(strict_types=1);

use Pollora\HexaBlock\Core\Blocks;
use Pollora\HexaBlock\Core\Infrastructure\Metadata\MetadataOverridesFactory;
use Pollora\HexaBlock\Core\Infrastructure\Override\OverrideResolverFactory;
use Pollora\HexaBlock\Core\Infrastructure\WordPress\BlockMetadataHooks;

/**
 * Runs the callback with no overrides hooked into WordPress by Blocks, then puts back the ones that were (those the
 * fixture theme booted while WordPress loaded): what a test asks of Blocks never reaches the next test.
 */
function blocks_hooks(): ?BlockMetadataHooks
{
    return Closure::bind(static fn (): ?BlockMetadataHooks => Blocks::$hooks, null, Blocks::class)();
}

function with_clean_blocks(Closure $test): void
{
    $hooks = blocks_hooks(...);
    $replace = Closure::bind(static function (?BlockMetadataHooks $hooks): void {
        Blocks::$hooks = $hooks;
    }, null, Blocks::class);

    $booted = $hooks();
    $booted?->unregister();
    $replace(null);

    try {
        $test();
    } finally {
        $hooks()?->unregister();
        $replace($booted);
        $booted?->register();
    }
}

/**
 * Registers the fixture block with a parent theme and a plugin directory that override its block.json, and the code
 * extension the callback asks for, as a plugin would: before the block is registered. Everything is undone afterwards.
 *
 * Unlike a catalog block (ADR 0001, R2), the fixture's block.json keeps "render": the merge tests register and render
 * the block with WordPress alone (block-renderer route, render_block()), without the engine's render callback, and check
 * that a partial block.json cannot replace its render.
 */
function with_merged_card(Closure $test, ?Closure $extend = null): void
{
    with_clean_blocks(function () use ($test, $extend): void {
        $fixtures = dirname(__DIR__).'/Fixtures/metadata';
        $theme = static fn (): string => $fixtures.'/parent';

        add_filter('stylesheet_directory', $theme);
        add_filter('template_directory', $theme);

        $resolver = OverrideResolverFactory::create()->addDirectory($fixtures.'/plugin');
        $resolver->flush();
        Blocks::boot(MetadataOverridesFactory::create($resolver));
        $extend?->__invoke();

        try {
            expect(register_block_type_from_metadata($fixtures.'/blocks/merge-card'))->toBeInstanceOf(WP_Block_Type::class);
            $test();
        } finally {
            unregister_block_type('hexablock/merge-card');
            remove_filter('stylesheet_directory', $theme);
            remove_filter('template_directory', $theme);
            $resolver->flush();
        }
    });
}

/**
 * Runs the callback and returns the E_USER_WARNING messages it raised (wp_trigger_error() under WP_DEBUG).
 *
 * @return list<string>
 */
function user_warnings(Closure $callback): array
{
    $warnings = [];
    set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    }, E_USER_WARNING);

    try {
        $callback();
    } finally {
        restore_error_handler();
    }

    return $warnings;
}

it('merges the partial block.json of a classic theme that calls Blocks::boot() in functions.php, variations of a file included', function (): void {
    // Nothing to set up: the fixture theme is active, calls Blocks::boot() in functions.php as the README says, and
    // a plugin registers the block on init. This test only reads what WordPress built.
    require_once ABSPATH.'wp-admin/includes/post.php';

    $registered = WP_Block_Type_Registry::get_instance()->get_registered('hexablock/theme-card');
    $editor = get_block_editor_server_block_settings()['hexablock/theme-card'] ?? [];
    $expected = [
        ['name' => 'horizontal', 'title' => 'Row', 'attributes' => ['color' => 'vert']],
        ['name' => 'wide', 'title' => 'Wide'],
    ];

    expect(get_stylesheet())->toBe('hexablock-classic')
        ->and($registered?->attributes['color'] ?? null)->toBe(['type' => 'string', 'default' => 'rouge'])
        ->and($registered?->get_variations())->toBe($expected)
        ->and($editor['attributes']['color']['default'] ?? null)->toBe('rouge')
        ->and($editor['variations'] ?? null)->toBe($expected);
});

it('hands the merged metadata to the editor', function (): void {
    with_merged_card(function (): void {
        require_once ABSPATH.'wp-admin/includes/post.php';

        $editor = get_block_editor_server_block_settings()['hexablock/merge-card'] ?? [];
        $registered = WP_Block_Type_Registry::get_instance()->get_registered('hexablock/merge-card');

        expect($editor['attributes']['color']['default'] ?? null)->toBe('rouge')
            ->and($editor['attributes']['badge'] ?? null)->toBe(['type' => 'string', 'default' => ''])
            ->and($editor['title'] ?? null)->toBe('Plugin card')
            ->and($editor['keywords'] ?? null)->toBe(['fiche'])
            ->and($editor['supports']['spacing'] ?? null)->toBe(['padding' => true])
            ->and(array_column($editor['variations'] ?? [], 'name'))->toBe(['horizontal'])
            // PHP and the editor see the same definition.
            ->and($registered?->attributes)->toBe($editor['attributes']);
    }, static function (): void {
        Blocks::extend('hexablock/merge-card')
            ->attributes(['badge' => ['type' => 'string', 'default' => '']])
            ->removeVariation('compact');
    });
});

it('accepts an attribute added by code in /wp/v2/block-renderer, and still rejects an unknown one', function (): void {
    $user = wp_insert_user(['user_login' => 'hexablock-metadata', 'user_pass' => wp_generate_password(), 'role' => 'editor']);
    expect($user)->toBeInt();
    $previous = get_current_user_id();
    wp_set_current_user(is_int($user) ? $user : 0);

    try {
        with_merged_card(function (): void {
            $render = static function (array $attributes): WP_REST_Response {
                $request = new WP_REST_Request('GET', '/wp/v2/block-renderer/hexablock/merge-card');
                $request->set_param('context', 'edit');
                $request->set_param('attributes', $attributes);

                return rest_ensure_response(rest_do_request($request));
            };

            $accepted = $render(['badge' => 'New']);
            $rejected = $render(['unknown' => 'x']);
            $data = $accepted->get_data();

            expect($accepted->get_status())->toBe(200)
                ->and(is_array($data) ? $data['rendered'] : null)->toBe('<div class="merge-card" data-color="rouge">New</div>')
                ->and($rejected->get_status())->toBe(400);
        }, static function (): void {
            Blocks::extend('hexablock/merge-card')->attributes(['badge' => ['type' => 'string', 'default' => '']]);
        });
    } finally {
        wp_set_current_user($previous);
        require_once ABSPATH.'wp-admin/includes/user.php';
        wp_delete_user(is_int($user) ? $user : 0);
    }
});

it('starts every test from a clean state: the extensions of the tests before are gone', function (): void {
    $booted = blocks_hooks();

    with_merged_card(function (): void {
        $registered = WP_Block_Type_Registry::get_instance()->get_registered('hexablock/merge-card');

        expect($registered?->attributes)->not->toHaveKey('badge')
            ->and(array_column($registered?->get_variations() ?? [], 'name'))->toBe(['horizontal', 'compact']);
    });

    // And the overrides the fixture theme booted are hooked again.
    expect(blocks_hooks())->toBe($booted)
        ->and($booted)->not->toBeNull()
        ->and(has_filter('block_type_metadata', [$booted, 'filter']))->toBe(BlockMetadataHooks::PRIORITY);
});

it('ignores a render or a file set by a partial block.json, with a warning in debug mode', function (): void {
    with_clean_blocks(function (): void {
        $fixtures = dirname(__DIR__).'/Fixtures/metadata';
        $resolver = OverrideResolverFactory::create()->addDirectory($fixtures.'/protected');
        $resolver->flush();
        Blocks::boot(MetadataOverridesFactory::create($resolver));

        try {
            $warnings = user_warnings(static function () use ($fixtures): void {
                register_block_type_from_metadata($fixtures.'/blocks/merge-card');
            });
            $rendered = render_block(['blockName' => 'hexablock/merge-card', 'attrs' => ['color' => 'rouge'], 'innerBlocks' => [], 'innerHTML' => '', 'innerContent' => []]);

            // The keys are ignored in both modes; wp_trigger_error() says so only under WP_DEBUG.
            expect($rendered)->toBe('<div class="merge-card" data-color="rouge"></div>')
                ->and($warnings)->toHaveCount(WP_DEBUG ? 2 : 0);

            if (WP_DEBUG) {
                expect(implode("\n", $warnings))->toContain('"render"', '"file"', 'protected/merge-card/block.json');
            }
        } finally {
            unregister_block_type('hexablock/merge-card');
            $resolver->flush();
        }
    });
});

it('warns in debug mode when code extends a block already registered', function (): void {
    with_merged_card(function (): void {
        $warnings = user_warnings(static function (): void {
            Blocks::extend('hexablock/merge-card')->defaults(['color' => 'noir']);
        });

        expect($warnings)->toHaveCount(WP_DEBUG ? 1 : 0);

        if (WP_DEBUG) {
            // wp_trigger_error() escapes the message: "->" reads "-&gt;".
            expect($warnings[0])->toContain("Blocks::extend('hexablock/merge-card')", 'defaults()', 'already registered');
        }
    });
});

/**
 * Registers core/post-terms again the way WordPress does (register_block_core_post_terms(): its block.json, plus a
 * variation_callback that builds one variation per public taxonomy), runs the callback, and registers it again after.
 */
function with_post_terms(Closure $test): void
{
    unregister_block_type('core/post-terms');
    register_block_core_post_terms();

    try {
        $test(WP_Block_Type_Registry::get_instance()->get_registered('core/post-terms'));
    } finally {
        unregister_block_type('core/post-terms');
        register_block_core_post_terms();
    }
}

it('removes and adds variations on a block whose variations come from a variation_callback, and keeps the others', function (): void {
    $dynamic = [];

    with_clean_blocks(function () use (&$dynamic): void {
        Blocks::boot();
        with_post_terms(function (?WP_Block_Type $block) use (&$dynamic): void {
            $dynamic = array_column($block?->get_variations() ?? [], 'name');
        });
    });

    with_clean_blocks(function () use ($dynamic): void {
        Blocks::extend('core/post-terms')->removeVariation('post_tag')->variations([['name' => 'hexablock-extra', 'title' => 'Extra']]);

        with_post_terms(function (?WP_Block_Type $block) use ($dynamic): void {
            require_once ABSPATH.'wp-admin/includes/post.php';
            $expected = [...array_values(array_diff($dynamic, ['post_tag'])), 'hexablock-extra'];

            expect($dynamic)->toContain('category', 'post_tag')
                ->and(array_column($block?->get_variations() ?? [], 'name'))->toBe($expected)
                ->and(array_column(get_block_editor_server_block_settings()['core/post-terms']['variations'] ?? [], 'name'))->toBe($expected);
        });
    });
});

it('lets WordPress migrate an override written in the old typography shape', function (): void {
    with_clean_blocks(function (): void {
        $fixtures = dirname(__DIR__).'/Fixtures/metadata';
        $resolver = OverrideResolverFactory::create()->addDirectory($fixtures.'/legacy');
        $resolver->flush();
        Blocks::boot(MetadataOverridesFactory::create($resolver));
        $notices = [];
        set_error_handler(static function (int $level, string $message) use (&$notices): bool {
            $notices[] = $message;

            return true;
        }, E_USER_NOTICE);

        try {
            register_block_type_from_metadata($fixtures.'/blocks/merge-card');
            $supports = WP_Block_Type_Registry::get_instance()->get_registered('hexablock/merge-card')?->supports ?? [];

            // The migration happens in both modes; its notice (_doing_it_wrong()) only under WP_DEBUG.
            expect($supports['typography']['fontSize'] ?? null)->toBeTrue()
                ->and($supports)->not->toHaveKey('fontSize')
                ->and($notices)->toHaveCount(WP_DEBUG ? 1 : 0);

            if (WP_DEBUG) {
                expect($notices[0])->toContain('fontSize');
            }
        } finally {
            restore_error_handler();
            unregister_block_type('hexablock/merge-card');
            $resolver->flush();
        }
    });
});

it('lets the arguments given to register_block_type() win over the merge', function (): void {
    with_clean_blocks(function (): void {
        $fixtures = dirname(__DIR__).'/Fixtures/metadata';
        $resolver = OverrideResolverFactory::create()->addDirectory($fixtures.'/plugin');
        $resolver->flush();
        Blocks::boot(MetadataOverridesFactory::create($resolver));

        try {
            register_block_type($fixtures.'/blocks/merge-card', ['title' => 'From the arguments']);
            $registered = WP_Block_Type_Registry::get_instance()->get_registered('hexablock/merge-card');

            expect($registered?->title)->toBe('From the arguments')
                ->and($registered?->attributes['color']['default'] ?? null)->toBe('vert'); // the partial still applies elsewhere
        } finally {
            unregister_block_type('hexablock/merge-card');
            $resolver->flush();
        }
    });
});

it('serves the merged variations of a variations file in /wp/v2/block-types', function (): void {
    $user = wp_insert_user(['user_login' => 'hexablock-block-types', 'user_pass' => wp_generate_password(), 'role' => 'editor']);
    $previous = get_current_user_id();
    wp_set_current_user(is_int($user) ? $user : 0);

    try {
        $response = rest_ensure_response(rest_do_request(new WP_REST_Request('GET', '/wp/v2/block-types/hexablock/theme-card')));
        $data = $response->get_data();

        expect($response->get_status())->toBe(200)
            ->and(array_column(is_array($data) ? $data['variations'] : [], 'name'))->toBe(['horizontal', 'wide']);
    } finally {
        wp_set_current_user($previous);
        require_once ABSPATH.'wp-admin/includes/user.php';
        wp_delete_user(is_int($user) ? $user : 0);
    }
});

it('warns in debug mode only when code extends a block registered without a block.json, before or after it registers', function (): void {
    with_clean_blocks(function (): void {
        Blocks::extend('hexablock/raw-card')->defaults(['color' => 'noir']);

        try {
            $registration = user_warnings(static function (): void {
                register_block_type('hexablock/raw-card', ['attributes' => ['color' => ['type' => 'string', 'default' => 'bleu']]]);
            });
            $late = user_warnings(static function (): void {
                Blocks::extend('hexablock/raw-card')->supports(['html' => false]);
            });
            $registered = WP_Block_Type_Registry::get_instance()->get_registered('hexablock/raw-card');

            // The extension never applies, in both modes; the warnings come with WP_DEBUG only.
            expect($registered?->attributes['color']['default'] ?? null)->toBe('bleu')
                ->and($registration)->toHaveCount(WP_DEBUG ? 1 : 0)
                ->and($late)->toHaveCount(WP_DEBUG ? 1 : 0);

            if (WP_DEBUG) {
                expect($registration[0])->toContain("Blocks::extend('hexablock/raw-card')", 'defaults()', 'never applies')
                    ->and($late[0])->toContain('supports()', 'never applies');
            }
        } finally {
            unregister_block_type('hexablock/raw-card');
        }
    });
});

it('warns in debug mode only when code extends a block under the name register_block_type() gives instead of its own', function (): void {
    with_clean_blocks(function (): void {
        $fixtures = dirname(__DIR__).'/Fixtures/metadata';
        Blocks::extend('acme/merge-card')->defaults(['color' => 'noir']);

        try {
            $warnings = user_warnings(static function () use ($fixtures): void {
                register_block_type($fixtures.'/blocks/merge-card', ['name' => 'acme/merge-card']);
            });

            expect(WP_Block_Type_Registry::get_instance()->get_registered('acme/merge-card')?->attributes['color']['default'] ?? null)->toBe('bleu')
                ->and($warnings)->toHaveCount(WP_DEBUG ? 1 : 0);
        } finally {
            unregister_block_type('acme/merge-card');
        }
    });
});

it('does not warn when code extends a block registered from its block.json', function (): void {
    with_clean_blocks(function (): void {
        $fixtures = dirname(__DIR__).'/Fixtures/metadata';
        Blocks::extend('hexablock/merge-card')->defaults(['color' => 'noir']);

        try {
            $warnings = user_warnings(static function () use ($fixtures): void {
                register_block_type_from_metadata($fixtures.'/blocks/merge-card');
            });

            expect($warnings)->toBe([])
                ->and(WP_Block_Type_Registry::get_instance()->get_registered('hexablock/merge-card')?->attributes['color']['default'] ?? null)->toBe('noir');
        } finally {
            unregister_block_type('hexablock/merge-card');
        }
    });
});

it('keeps the type of an attribute that an override sets to null, in both modes, so that WordPress still validates it', function (): void {
    $user = wp_insert_user(['user_login' => 'hexablock-type-null', 'user_pass' => wp_generate_password(), 'role' => 'editor']);
    $previous = get_current_user_id();
    wp_set_current_user(is_int($user) ? $user : 0);

    try {
        with_clean_blocks(function (): void {
            $fixtures = dirname(__DIR__).'/Fixtures/metadata';
            Blocks::extend('hexablock/merge-card')->attributes(['color' => ['type' => null, 'default' => 'rouge']]);

            try {
                $warnings = user_warnings(static function () use ($fixtures): void {
                    register_block_type_from_metadata($fixtures.'/blocks/merge-card');
                });
                $render = static function (array $attributes): WP_REST_Response {
                    $request = new WP_REST_Request('GET', '/wp/v2/block-renderer/hexablock/merge-card');
                    $request->set_param('context', 'edit');
                    $request->set_param('attributes', $attributes);

                    return rest_ensure_response(rest_do_request($request));
                };
                $valid = $render(['color' => 'vert']);
                $invalid = $render(['color' => ['not', 'a', 'string']]);

                expect(WP_Block_Type_Registry::get_instance()->get_registered('hexablock/merge-card')?->attributes['color'] ?? null)
                    ->toBe(['type' => 'string', 'default' => 'rouge'])
                    ->and($valid->get_status())->toBe(200)
                    ->and($invalid->get_status())->toBe(400)
                    ->and($warnings)->toHaveCount(WP_DEBUG ? 1 : 0);

                if (WP_DEBUG) {
                    expect($warnings[0])->toContain('"type": null', '"color"', "Blocks::extend('hexablock/merge-card')", 'attributes()');
                }
            } finally {
                unregister_block_type('hexablock/merge-card');
            }
        });
    } finally {
        wp_set_current_user($previous);
        require_once ABSPATH.'wp-admin/includes/user.php';
        wp_delete_user(is_int($user) ? $user : 0);
    }
});
