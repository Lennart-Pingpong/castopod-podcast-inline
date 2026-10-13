<?php
/*
 * podcast-inline: Diese Route zeigt die neue Podcast-Startseite.
 * /@handle (activity) und /@handle/episodes rendern denselben Inhalt.
 * Castopods Original (1.15.5) liegt unter upstream/1.15.5/.
 */
?>
<?= $this->extend('podcast-inline/_layout') ?>

<?= $this->section('content') ?>
<?= $this->include('podcast-inline/startseite') ?>
<?= $this->endSection() ?>
