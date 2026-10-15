<?php
/**
 * podcast-inline: Abschnitt "Schreib uns" (#schreib-uns).
 *
 * Mail-Knopf nur, wenn die Inhaber-Adresse im Backend NICHT aus dem Feed
 * ausgeblendet ist (Plan O3). Darunter Castopods Aktivitäten (Fediverse):
 * die letzten 5 Beiträge sichtbar, der Rest aufklappbar – rein im Browser,
 * damit der Seitencache (ein Eintrag je Route) nicht nach Abfrageparametern
 * unterscheiden muss. Wer für diesen Podcast schreiben darf, sieht Castopods
 * Beitrags-Editor – er schreibt als dieser Podcast (Etappe 4, Modules\Schreiben).
 *
 * @var \App\Entities\Podcast $podcast
 * @var list<\App\Entities\Post> $beitraege
 */

$mailSichtbar = ! $podcast->is_owner_email_removed_from_feed && trim((string) $podcast->owner_email) !== '';
$fediAdresse = '@' . $podcast->actor->username . '@' . $podcast->actor->domain;
$sichtbar = array_slice($beitraege, 0, 5);
$weitere = array_slice($beitraege, 5);
?>
<section id="schreib-uns" class="pi-abschnitt" aria-labelledby="pi-schreib-uns-titel">
    <h2 id="pi-schreib-uns-titel" class="pi-h2">Schreib uns</h2>
    <div class="pi-lesetext pi-schmal">
        <p>Fragen, Lob, Themenwünsche? Wir freuen uns über deine Nachricht.</p>
    </div>
    <?php if ($mailSichtbar): ?>
        <p class="pi-knoepfe">
            <a class="pi-knopf pi-knopf--primaer" data-pi="mail" href="mailto:<?= esc($podcast->owner_email, 'attr') ?>">Schreib uns eine Mail</a>
        </p>
    <?php endif; ?>

    <h3 class="pi-h3">Aktivitäten</h3>
    <p class="pi-hinweis">Du bist im Fediverse (z.&nbsp;B. Mastodon)? Folge <strong><?= esc($fediAdresse) ?></strong> und antworte direkt auf unsere Beiträge.</p>

    <?php if (\Modules\Schreiben\Recht::darfBeitrag($podcast->id)): ?>
        <?php // Etappe 4: Editor schreibt immer als DIESER Podcast – nur wer für ihn schreiben darf, sieht ihn.?>
        <?php helper('form'); ?>
        <form action="<?= route_to('pi-beitrag', esc($podcast->handle)) ?>" method="POST" data-pi="beitrag-editor" class="flex p-4 mb-4 shadow bg-elevated gap-x-2 rounded-conditional-2xl pi-schmal">
            <?= csrf_field() ?>
            <img src="<?= $podcast->actor->avatar_image_url ?>" alt="<?= esc($podcast->actor->display_name) ?>" data-pi="schreibt-als" class="w-10 h-10 rounded-full aspect-square" loading="lazy" />
            <div class="flex flex-col flex-1 min-w-0 gap-y-2">
                <?= view('_message_block') ?>
                <Forms.Textarea
                    name="message"
                    required="true"
                    placeholder="<?= lang('Post.form.message_placeholder') ?>"
                    rows="2" />
                <Forms.Input
                    name="episode_url"
                    type="url"
                    placeholder="<?= lang('Post.form.episode_url_placeholder') . ' (' . lang('Common.optional') . ')' ?>" />
                <?php // @icon("send-plane-2-fill")?>
                <Button variant="primary" size="small" type="submit" class="self-end" iconRight="send-plane-2-fill"><?= lang('Post.form.submit') ?></Button>
            </div>
        </form>
    <?php endif; ?>

    <?php if ($beitraege === []): ?>
        <p class="pi-leer">Noch keine Beiträge.</p>
    <?php else: ?>
        <div class="pi-beitraege pi-schmal" data-pi="beitraege">
            <?php foreach ($sichtbar as $key => $post): ?>
                <?= view('podcast-inline/_beitrag', [
                    'index'   => $key,
                    'post'    => $post,
                    'podcast' => $podcast,
                ]) ?>
            <?php endforeach; ?>
            <?php if ($weitere !== []): ?>
                <details class="pi-weitere">
                    <summary class="pi-knopf">Alle Aktivitäten anzeigen (<?= count($beitraege) ?>)</summary>
                    <div class="pi-beitraege">
                        <?php foreach ($weitere as $key => $post): ?>
                            <?= view('podcast-inline/_beitrag', [
                                'index'   => $key + 5,
                                'post'    => $post,
                                'podcast' => $podcast,
                            ]) ?>
                        <?php endforeach; ?>
                    </div>
                </details>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</section>
