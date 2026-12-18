<?php

declare(strict_types=1);

/** @var array<string, mixed> $attributes */
printf('<div class="merge-card" data-color="%s">%s</div>', esc_attr((string) ($attributes['color'] ?? '')), esc_html((string) ($attributes['badge'] ?? '')));
