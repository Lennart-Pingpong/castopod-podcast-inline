<?php
/*
 * podcast-inline: Route /@handle/episodes/<slug>/transcript zeigt die neue Einzelfolge.
 * Alle vier Folgen-Routen (Kommentare, Aktivität, Kapitel, Transkript) rendern
 * dieselbe Seite; $fokus springt zum passenden Abschnitt (Transkript aufgeklappt).
 * Castopods Original (1.15.5) liegt unter upstream/1.15.5/.
 */
?>
<?= $this->extend('episode/_layout') ?>

<?= $this->section('content') ?>
<?= view('podcast-inline/folge', [
    'podcast' => $podcast,
    'episode' => $episode,
    'fokus'   => 'transkript',
]) ?>
<?= $this->endSection() ?>
