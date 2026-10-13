<?php
/**
 * podcast-inline: Layout der Podcast-Startseite und der Einzelfolge
 * (episode/_layout.php erweitert dieses Layout).
 *
 * Abgeleitet aus podcast/_layout.php (Castopod 1.15.5). Unterschiede:
 * kein runder Avatar und kein Titel im Banner, keine Reiter, keine Seitenleiste
 * (die wird zur Fußzeile podcast-inline/_footer), Inhalt in voller Breite,
 * eigene Schriften und eigenes Stylesheet aus /podcast-inline/.
 * Bei einem Castopod-Update den <head> gegen podcast/_layout.php abgleichen.
 *
 * Versionsparameter ?v=<mtime>: /podcast-inline/* wird mit einem Jahr "immutable"
 * ausgeliefert. Ohne neue URL sähen wiederkehrende Besucher geänderte CSS/JS erst
 * nach einem Jahr. Live liegt die gerenderte Seite im Seitencache – nach dem
 * Rollout ist `php spark cache:clear` ohnehin Pflicht, dann stimmen die URLs.
 */

$piVersion = static fn (string $datei): string => $datei . '?v=' . (@filemtime(FCPATH . ltrim($datei, '/')) ?: '0');
?>
<?= helper('page') ?>

<!DOCTYPE html>
<html lang="<?= service('request')
    ->getLocale() ?>">

<head>
    <meta charset="UTF-8"/>
    <meta name="viewport" content="width=device-width, initial-scale=1.0"/>
    <link rel="icon" type="image/x-icon" href="<?= get_site_icon_url('ico') ?>" />
    <link rel="apple-touch-icon" href="<?= get_site_icon_url('180') ?>">
    <link rel="manifest" href="<?= route_to('podcast-webmanifest', esc($podcast->handle)) ?>">
    <meta name="theme-color" content="<?= \App\Controllers\WebmanifestController::THEME_COLORS[service('settings')->get('App.theme')]['theme'] ?>">
    <script>
    // Check that service workers are supported
    if ('serviceWorker' in navigator) {
        // Use the window load event to keep the page load performant
        window.addEventListener('load', () => {
            navigator.serviceWorker.register('/sw.js');
        });
    }
    </script>

    <?= $metatags ?>

    <link rel='stylesheet' type='text/css' href='<?= route_to('themes-colors-css') ?>' />
    <?= service('vite')
        ->asset('styles/index.css') ?>
    <?= service('vite')
        ->asset('js/app.ts') ?>
    <?= service('vite')
        ->asset('js/podcast.ts') ?>
    <?= service('vite')
        ->asset('js/audio-player.ts') ?>
    <link rel="stylesheet" href="<?= $piVersion('/podcast-inline/fonts.css') ?>" />
    <link rel="stylesheet" href="<?= $piVersion('/podcast-inline/podcast-inline.css') ?>" />
    <script src="<?= $piVersion('/podcast-inline/podcast-inline.js') ?>" defer></script>
</head>

<body class="pi-body flex flex-col min-h-screen bg-base theme-<?= service('settings')
        ->get('App.theme') ?>">
    <?php if (can_user_interact()): ?>
        <?= $this->include('_admin_navbar') ?>
    <?php endif; ?>

    <div class="pi-rahmen">
        <header class="pi-banner bg-header" style="background-image: url('<?= get_podcast_banner_url($podcast, $podcast->banner instanceof \Modules\Media\Entities\Image ? 'federation' : 'medium') ?>');">
            <div class="pi-banner-knoepfe">
                <?php if (in_array(true, array_column($podcast->fundingPlatforms, 'is_visible'), true)): ?>
                    <button class="inline-flex items-center px-4 text-xs font-semibold leading-8 tracking-wider text-red-600 uppercase bg-white rounded-full shadow hover:text-red-500 focus:ring-accent" data-toggle="funding-links" data-toggle-class="hidden"><?= icon('heart-fill', [
                        'class' => 'mr-2 text-sm',
                    ]) ?><?= lang('Podcast.sponsor') ?></button>
                <?php endif; ?>
                <?= anchor_popup(
                    route_to('follow', esc($podcast->handle)),
                    icon('social:castopod', [
                        'class' => 'mr-2 text-xl text-black/75 group-hover:text-black',
                    ]) .
                    lang('Podcast.follow'),
                    [
                        'width'  => 420,
                        'height' => 620,
                        'class'  => 'group inline-flex items-center px-4 text-xs tracking-wider font-semibold text-black uppercase rounded-full leading-8 shadow focus:ring-accent bg-white',
                    ],
                ) ?>
            </div>
        </header>
        <?= $this->include('podcast/_partials/premium_banner') ?>

        <main class="pi-inhalt">
            <?= $this->renderSection('content') ?>
        </main>
    </div>

    <?= $this->include('podcast-inline/_footer') ?>

    <?php if (in_array(true, array_column($podcast->fundingPlatforms, 'is_visible'), true)): ?>
        <?= $this->include('podcast/_partials/funding_links_modal') ?>
    <?php endif; ?>

</body>
