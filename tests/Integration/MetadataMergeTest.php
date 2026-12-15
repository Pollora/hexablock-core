<?php

declare(strict_types=1);

use Pollora\HexaBlock\Core\Blocks;
use Pollora\HexaBlock\Core\Infrastructure\Metadata\MetadataOverridesFactory;
use Pollora\HexaBlock\Core\Infrastructure\Override\OverrideResolverFactory;

/**
 * Registers the fixture block with a parent theme and a plugin directory that override its block.json, and a code
 * extension, then runs the callback; everything is undone afterwards.
 */
function with_merged_card(Closure $test): void
{
    $fixtures = dirname(__DIR__).'/Fixtures/metadata';
    $theme = static fn (): string => $fixtures.'/parent';

    add_filter('stylesheet_directory', $theme);
    add_filter('template_directory', $theme);

    $resolver = OverrideResolverFactory::create()->addDirectory($fixtures.'/plugin');
    $resolver->flush();
    Blocks::boot(MetadataOverridesFactory::create($resolver));
    Blocks::extend('hexablock/merge-card')
        ->attributes(['badge' => ['type' => 'string', 'default' => '']])
        ->removeVariation('compact');

    try {
        expect(register_block_type_from_metadata($fixtures.'/blocks/merge-card'))->toBeInstanceOf(WP_Block_Type::class);
        $test();
    } finally {
        unregister_block_type('hexablock/merge-card');
        remove_filter('stylesheet_directory', $theme);
        remove_filter('template_directory', $theme);
        Blocks::boot(MetadataOverridesFactory::create());
        $resolver->flush();
    }
}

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
        });
    } finally {
        wp_set_current_user($previous);
        require_once ABSPATH.'wp-admin/includes/user.php';
        wp_delete_user(is_int($user) ? $user : 0);
    }
});
