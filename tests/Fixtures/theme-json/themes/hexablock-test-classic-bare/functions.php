<?php

declare(strict_types=1);

/*
 * A classic theme without theme.json sets the theme layer from PHP, with the same keys as a theme.json.
 * Comment this filter out to see the defaults of the block.
 */
add_filter('wp_theme_json_data_theme', static fn (WP_Theme_JSON_Data $data): WP_Theme_JSON_Data => $data->update_with([
    'version' => 3,
    'styles' => ['blocks' => ['hexablock/swatch' => [
        'color' => ['background' => '#9333ea'],
        'spacing' => ['padding' => '2.5rem'],
    ]]],
]));
