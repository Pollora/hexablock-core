<?php declare(strict_types=1); ?>
<section <?= get_block_wrapper_attributes(['class' => 'shell'.($isPreview ? ' is-preview' : '')]) ?>><aside><?= do_blocks('<!-- wp:acme/card {"title":"Nested"} --><!-- wp:paragraph --><p>Nested inner</p><!-- /wp:paragraph --><!-- /wp:acme/card -->') ?></aside><InnerBlocks class="shell__body" /></section>
