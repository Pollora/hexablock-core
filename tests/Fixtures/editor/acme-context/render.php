<?php declare(strict_types=1); ?>
<p class="context"><?= htmlspecialchars(sprintf('postId=%s;postType=%s;queryId=%s;tone=%s;extra=%s;comment=%s;title=%s', $block->context['postId'] ?? '', $block->context['postType'] ?? '', $block->context['queryId'] ?? '', $block->context['acme/tone'] ?? '', $block->context['extra'] ?? '', $block->context['commentId'] ?? '', get_the_title())) ?></p>
