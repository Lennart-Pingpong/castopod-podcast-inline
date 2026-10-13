<?php
/**
 * podcast-inline: ein Beitrag aus den Aktivitäten – wie in podcast/activity.php (Castopod-Partials).
 *
 * @var int $index
 * @var \App\Entities\Post $post
 * @var \App\Entities\Podcast $podcast
 */
?>
<?php if ($post->reblog_of_id !== null): ?>
    <?= view('post/_partials/reblog', [
        'index'   => $index,
        'post'    => $post->reblog_of_post,
        'podcast' => $podcast,
    ]) ?>
<?php else: ?>
    <?= view('post/_partials/card', [
        'index'   => $index,
        'post'    => $post,
        'podcast' => $podcast,
    ]) ?>
<?php endif; ?>
