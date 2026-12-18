<?php declare(strict_types=1); ?>
<section <?= get_block_wrapper_attributes(['class' => 'card'.($isPreview ? ' is-preview' : '')]) ?>><h2><?= htmlspecialchars((string) $attributes['title']) ?></h2><InnerBlocks class="card__body" /></section>
