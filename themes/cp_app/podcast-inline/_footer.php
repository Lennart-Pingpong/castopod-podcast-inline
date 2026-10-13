<?php
/**
 * podcast-inline: Fußzeile = Castopods bisherige Seitenleiste (podcast/_partials/sidebar.php, Plan O4):
 * RSS, "Finde … auf" (Social), "Hören auf" (Podcast-Apps), Instanz-Seiten, Copyright, Powered by.
 * Auch auf der Einzelfolge.
 *
 * "Hören auf" nur auf der Einzelfolge (Lennart 11.10.: auf der Startseite stehen die
 * Apps schon groß unter "Abonnieren", dort in der Fußzeile weglassen). Erkannt am
 * Controller, nicht an $episode: Castopod speichert View-Daten (saveData), die
 * Kacheln der Startseite reichen ein $episode weiter.
 *
 * @var \App\Entities\Podcast $podcast
 */

$mitApps = str_ends_with(service('router')->controllerName(), 'EpisodeController');
?>
<?php // Castopods podcast.ts sucht aside[data-sidebar-toggler=sidebar]; fehlt es, wirft es einen JS-Fehler. Ohne data-toggle-class tut es nichts. ?>
<aside data-sidebar-toggler="sidebar" hidden></aside>
<footer class="pi-footer" data-pi="footer">
    <div class="pi-footer-innen">
        <div class="pi-footer-spalte">
            <a href="<?= $podcast->feed_url ?>" class="pi-footer-rss" target="_blank" rel="noopener noreferrer">
                <?= icon('rss-fill', [
                    'class' => 'pi-rss-logo',
                ]) . lang('Podcast.feed') ?>
            </a>
        </div>
        <?php if (in_array(true, array_column($podcast->socialPlatforms, 'is_visible'), true)): ?>
            <div class="pi-footer-spalte">
                <h2 class="pi-footer-titel"><?= lang('Podcast.find_on', [
                    'podcastTitle' => $podcast->title,
                ]) ?></h2>
                <div class="pi-footer-icons pi-footer-social" data-pi="footer-social">
                    <?php foreach ($podcast->socialPlatforms as $socialPlatform): ?>
                        <?php if ($socialPlatform->is_visible): ?>
                            <?= anchor(
                                esc($socialPlatform->link_url),
                                icon($socialPlatform->type . ':' . $socialPlatform->slug),
                                [
                                    'target'       => '_blank',
                                    'rel'          => 'noopener noreferrer',
                                    'data-tooltip' => 'bottom',
                                    'title'        => $socialPlatform->label,
                                ],
                            ) ?>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>
        <?php if ($mitApps && in_array(true, array_column($podcast->podcastingPlatforms, 'is_visible'), true)): ?>
            <div class="pi-footer-spalte" data-pi="footer-apps">
                <h2 class="pi-footer-titel"><?= lang('Podcast.listen_on') ?></h2>
                <div class="pi-footer-icons">
                    <?php foreach ($podcast->podcastingPlatforms as $podcastingPlatform): ?>
                        <?php if ($podcastingPlatform->is_visible): ?>
                            <?= anchor(
                                esc($podcastingPlatform->link_url),
                                icon(sprintf('%s:%s', $podcastingPlatform->type, $podcastingPlatform->slug)),
                                [
                                    'target'       => '_blank',
                                    'rel'          => 'noopener noreferrer',
                                    'data-tooltip' => 'bottom',
                                    'title'        => $podcastingPlatform->label,
                                ],
                            ) ?>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>
    </div>
    <div class="pi-footer-unten">
        <?= render_page_links('pi-footer-seiten', $podcast->handle) ?>
        <p><?= esc($podcast->copyright) ?></p>
        <p><?= lang('Common.powered_by', [
            'castopod' => '<a class="pi-footer-castopod" href="https://castopod.org" target="_blank" rel="noreferrer noopener">Castopod' . icon('social:castopod', [
                'class' => 'ml-1',
            ]) . '</a>',
        ], null, false) ?></p>
    </div>
</footer>
