<?php
/**
 * podcast-inline: Abschnitt "Abonnieren" (#abonnieren).
 *
 * Ein Knopf je Podcast-App, die im Backend unter "Verbreitung → Podcast-Apps"
 * als sichtbar eingetragen ist (Tabelle cp_platforms, Typ "podcasting").
 * Neue Plattformen erscheinen ohne Codeänderung. Dazu der RSS-Feed mit Kopierknopf.
 *
 * @var \App\Entities\Podcast $podcast
 */

$apps = array_values(array_filter(
    $podcast->podcastingPlatforms,
    static fn ($p): bool => $p->is_visible && trim((string) $p->link_url) !== '',
));
?>
<section id="abonnieren" class="pi-abschnitt" aria-labelledby="pi-abonnieren-titel">
    <h2 id="pi-abonnieren-titel" class="pi-h2">Abonnieren</h2>
    <div class="pi-lesetext pi-schmal">
        <p>Hör uns, wo du am liebsten hörst – neue Folgen kommen dann von selbst.</p>
    </div>
    <?php if ($apps !== []): ?>
        <ul class="pi-apps" data-pi="apps">
            <?php foreach ($apps as $app): ?>
                <li>
                    <a class="pi-app" data-pi="app" data-slug="<?= esc($app->slug, 'attr') ?>" href="<?= esc($app->link_url, 'attr') ?>" target="_blank" rel="noopener noreferrer">
                        <?= icon(sprintf('%s:%s', $app->type, $app->slug), [
                            'class' => 'pi-app-logo',
                        ]) ?>
                        <span><?= esc($app->label) ?></span>
                    </a>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <div class="pi-rss" data-pi="rss">
        <a class="pi-app" href="<?= $podcast->feed_url ?>" target="_blank" rel="noopener noreferrer">
            <?= icon('rss-fill', [
                'class' => 'pi-app-logo pi-rss-logo',
            ]) ?>
            <span>RSS-Feed</span>
        </a>
        <label class="pi-rss-feld">
            <span class="pi-unsichtbar">Feed-Adresse</span>
            <input type="text" readonly value="<?= esc($podcast->feed_url, 'attr') ?>" data-pi="rss-adresse" />
        </label>
        <button type="button" class="pi-knopf pi-knopf--klein" data-pi="rss-kopieren" data-kopiert="Kopiert ✓">Adresse kopieren</button>
    </div>
</section>
