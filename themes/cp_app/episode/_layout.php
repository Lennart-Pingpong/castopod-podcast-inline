<?php
/*
 * podcast-inline: Rahmen aller Folgenseiten (/@handle/episodes/<slug> und die
 * Unterrouten /activity, /chapters, /transcript, /comments/<id>).
 *
 * Ganz ersetzt: dasselbe Layout wie die Startseite (Banner oben ohne Avatar,
 * keine Reiter, keine Seitenleiste, Fußzeile podcast-inline/_footer mit
 * "Hören auf"). Die Einzelfolge selbst ist podcast-inline/folge.php.
 * Castopods Original (1.15.5) liegt unter upstream/1.15.5/.
 * Die Vorschau unveröffentlichter Folgen nutzt episode/_layout-preview.php (unverändert).
 */
?>
<?= $this->extend('podcast-inline/_layout') ?>

<?= $this->section('content') ?>
<?= $this->renderSection('content') ?>
<?= $this->endSection() ?>
