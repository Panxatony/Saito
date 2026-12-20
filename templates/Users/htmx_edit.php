<?php
/**
 * User settings as an htmx island page (strangler-fig PoC).
 *
 * Reachable at /users/htmx-edit. A focused, island-styled version of the main
 * settings form (the most-edited fields); saved via the same allowed-field
 * patch as edit(). Native FormHelper form (CSRF token in the body). The
 * `form-control` / `form-check-input` classes make the shared theme style the
 * inputs (the Saito convention).
 *
 * @var \App\View\AppView $this
 * @var \App\Model\Entity\User $user
 * @var array $availableThemes
 */
?>
<div class="users edit">
    <?= $this->element('layout/htmx_back') ?>
    <?php // Avatar upload / delete (own account). Native multipart form posting to
          // htmxAvatar, which saves and redirects back here. ?>
    <div class="card mb-3">
        <div class="card-header">
            <?= $this->Layout->panelHeading(__('user_avatar')) ?>
        </div>
        <div class="card-body">
            <div style="display:flex; align-items:center; gap:1rem; flex-wrap:wrap;">
                <div><?= $this->User->getAvatar($user, ['link' => false]) ?></div>
                <div style="flex:1; min-width:14rem;">
                    <?= $this->Form->create($user, [
                        'url' => ['action' => 'htmxAvatar', $user->get('id')], 'type' => 'file',
                    ]) ?>
                    <?= $this->Form->control('avatar', [
                        'class' => 'form-control', 'type' => 'file', 'required' => false, 'label' => false,
                    ]) ?>
                    <div style="margin-top:.5rem;">
                        <?= $this->Form->button(__('gn.btn.save.t'), ['type' => 'submit', 'class' => 'btn btn-primary']) ?>
                        <?php if (!empty($user->get('avatar'))) : ?>
                            <?= $this->Form->button(__('gn.btn.delete.t'), [
                                'type' => 'submit', 'class' => 'btn btn-link',
                                'name' => 'avatarDelete', 'value' => '1',
                            ]) ?>
                        <?php endif; ?>
                    </div>
                    <?= $this->Form->end() ?>
                </div>
            </div>
        </div>
    </div>

    <div class="card mb-3">
        <div class="card-header">
            <?= $this->Layout->panelHeading(__('Settings')) ?>
        </div>
        <div class="card-body">
            <?php
            echo $this->Form->create($user, ['url' => ['action' => 'htmxEdit'], 'type' => 'post']);

            echo $this->Form->control('user_email', ['class' => 'form-control', 'label' => __('userlist_email')]);
            // Only checked when the address above changes: password resets go
            // there, so changing it takes the password of whoever is editing.
            echo $this->Form->control('password_current', [
                'class' => 'form-control',
                'type' => 'password',
                'value' => '',
                'required' => false,
                'autocomplete' => 'current-password',
                'label' => __('user.edit.email.password'),
            ]);
            echo $this->Html->tag('p', h(__('user.edit.email.password.help')), ['class' => 'form-text text-muted']);
            echo $this->Form->control('user_real_name', ['class' => 'form-control', 'label' => __('user_real_name')]);
            echo $this->Form->control('user_hp', ['class' => 'form-control', 'label' => __('user_hp')]);
            echo $this->Form->control('user_place', ['class' => 'form-control', 'label' => __('user_place')]);
            echo $this->Form->control('profile', [
                'class' => 'form-control', 'type' => 'textarea', 'rows' => 3, 'label' => __('user_profile'),
            ]);
            echo $this->Form->control('signature', [
                'class' => 'form-control', 'type' => 'textarea', 'rows' => 3, 'label' => __('user_signature'),
            ]);

            if (!empty($availableThemes)) {
                echo $this->Form->control('user_theme', [
                    'class' => 'form-control', 'type' => 'select', 'options' => $availableThemes, 'label' => __('user_theme'),
                ]);
            }

            // --- Preferences (parity with the classic settings page) -----------

            // Thread sort order (start time vs. last answer).
            echo $this->Form->control('user_sort_last_answer', [
                'type' => 'radio',
                'label' => __('user_sort_last_answer'),
                'options' => [
                    '0' => __('user_sort_last_answer_time'),
                    '1' => __('user_sort_last_answer_last_answer'),
                ],
            ]);

            // The "reload the forum every N minutes" setting used to sit here. It
            // was read by AutoReloadComponent, which was removed as never-loaded
            // — so the field took a number, saved it, and nothing ever acted on
            // it. Offering a switch that does nothing is worse than not offering
            // it; the column is left in place, there is no schema change here.

            // Custom thread-line colours. These are a tri-state: a colour, or
            // "unset" so the theme decides. Saito stores unset as an empty value
            // or a bare '#' (UserHelper::colors() skips both), but
            // <input type="color"> cannot express "unset" — it always reports a
            // colour, and an invalid value shows as black. Rendering the raw
            // value therefore both looked broken (three black swatches) and, on
            // save, would have written #000000 and dyed the thread lines black.
            // So each colour gets an explicit "use the theme's colour" checkbox.
            //
            // Row order: what it applies to, then the decision, then the colour
            // the decision governs. The checkbox sat at the far right first,
            // where it read as an afterthought to a colour already chosen; put
            // in front of everything it read as the swatch's own label. Between
            // the two it belongs to neither by accident and to both on purpose.
            echo '<div class="input"><label>' . h(__('user_colors')) . '</label>';
            foreach (
                [
                'user_color_new_postings' => 'user_color_new_postings_exp',
                'user_color_old_postings' => 'user_color_old_postinings_exp',
                'user_color_actual_posting' => 'user_color_actual_posting_exp',
                ] as $colourField => $expKey
            ) {
                $stored = (string)$user->get($colourField);
                $isSet = (bool)preg_match('/^#[0-9a-f]{6}$/i', $stored);
                echo '<div class="settings-colour-row">';
                echo '<span class="settings-colour-label">' . h(__($expKey)) . '</span>';
                echo '<label class="settings-colour-default">';
                echo $this->Form->checkbox($colourField . '_default', [
                    'checked' => !$isSet, 'hiddenField' => false,
                    'class' => 'form-check-input',
                ]);
                echo ' ' . h(__('user_colors.default')) . '</label>';
                echo $this->Form->control($colourField, [
                    'type' => 'color', 'label' => false,
                    'value' => $isSet ? $stored : '#808080',
                    'class' => 'settings-colour-input',
                ]);
                echo '</div>';
            }
            echo '</div>';

            // Checkbox preferences. Clean Bootstrap-4 rows (`.form-check > input +
            // label`); escape=false so a label's literal `&nbsp;` is a space.
            $checkboxes = [
                'user_automaticaly_mark_as_read' => 'user_automaticaly_mark_as_read',
                'user_signatures_hide' => 'user_signatures_hide_exp',
                'user_signatures_images_hide' => 'user_signatures_images_hide_exp',
                'inline_view_on_click' => 'inline_view_on_click',
                'user_show_thread_collapsed' => 'user_show_thread_collapsed_exp',
                'personal_messages' => 'user_pers_msg',
                'user_category_override' => 'user_category_override_exp',
            ];
            foreach ($checkboxes as $field => $labelKey) {
                echo '<div class="form-check">';
                echo $this->Form->checkbox($field, ['class' => 'form-check-input', 'id' => $field]);
                echo $this->Form->label($field, __($labelKey), [
                    'class' => 'form-check-label', 'for' => $field, 'escape' => false,
                ]);
                echo '</div>';
            }

            // Which categories to show on the front page. Only meaningful
            // together with the "Kategorienfilter" switch above — the stored
            // selection is ignored while that is off — so the list sits right
            // below it and says so. More than one category, or there is nothing
            // to choose.
            if (count($readableCategories) > 1) {
                echo '<div class="input settings-categories">';
                echo '<label>' . h(__('user_categories.pick')) . '</label>';
                echo '<p class="settings-categories-exp">' . h(__('user_categories.pick_exp')) . '</p>';
                foreach ($readableCategories as $categoryId => $categoryTitle) {
                    echo '<div class="form-check">';
                    echo $this->Form->checkbox("categories.{$categoryId}", [
                        'checked' => isset($selectedCategories[$categoryId]),
                        'hiddenField' => false,
                        'class' => 'form-check-input',
                        'id' => "category-{$categoryId}",
                    ]);
                    echo $this->Form->label("category-{$categoryId}", h($categoryTitle), [
                        'class' => 'form-check-label', 'for' => "category-{$categoryId}",
                    ]);
                    echo '</div>';
                }
                echo '</div>';
            }

            echo $this->Form->button(__('Submit'), ['type' => 'submit', 'class' => 'btn btn-primary']);
            echo $this->Form->end();
            ?>
            <p style="margin-top: 1rem;">
                <?php // Opens the overlay; the href is the no-JS fallback. ?>
                <a href="<?= $this->request->getAttribute('webroot') ?>users/htmx-change-password"
                   class="js-passwordModalOpen"
                   data-modal-url="<?= $this->request->getAttribute('webroot') ?>users/htmx-change-password">
                    <?= h(__('change_password_link')) ?>
                </a>
            </p>
            <p>
                <a href="<?= $this->request->getAttribute('webroot') ?>users/htmx-two-factor">
                    <?= h(__('user.2fa.settings.t')) ?>
                </a>
                <span class="infoText"><?= h(__('user.2fa.settings.exp')) ?></span>
            </p>
            <?php // A bare button form like logout: no fields, CSRF by token. ?>
            <form method="post" action="<?= h($this->request->getAttribute('webroot') . 'users/logout-everywhere') ?>"
                  style="margin-bottom: 1rem;">
                <input type="hidden" name="_csrfToken"
                       value="<?= h((string)$this->request->getAttribute('csrfToken')) ?>">
                <button type="submit" class="btn btn-link p-0 align-baseline">
                    <?= h(__('user.logout.everywhere.link')) ?>
                </button>
                <span class="infoText"><?= h(__('user.logout.everywhere.exp')) ?></span>
            </form>
            <?php // A member's right to a copy of their own data is worthless if
                  // they cannot find it, so it sits beside the password link
                  // rather than in a legal page nobody opens. A plain link:
                  // the response is a file download, and htmx would swallow it. ?>
            <p>
                <a href="<?= $this->request->getAttribute('webroot') ?>users/export" download>
                    <?= h(__('user.export.link')) ?>
                </a>
                <span class="infoText"><?= h(__('user.export.exp')) ?></span>
            </p>
        </div>
    </div>

    <?php // Display preference (stored per browser like the night/day theme). ?>
    <div class="card mb-3">
        <div class="card-header">
            <?= $this->Layout->panelHeading(__('Font size')) ?>
        </div>
        <div class="card-body">
            <?php // Four buttons that all say "A", differing only in how big the A
                  // is — which tells you they are sizes but not *which* size, and
                  // nothing distinguishes the one that is the normal size. The
                  // percentage goes in `title` (shown on hover, needs no script and
                  // nothing the content-security policy could object to) and in
                  // `aria-label`, which is what a screen reader announces instead of
                  // four identical letters. ?>
            <div class="btn-group js-font-scale-group" role="group" aria-label="<?= h(__('Font size')) ?>">
                <?php foreach (['90' => 'A', '100' => 'A', '112' => 'A', '125' => 'A'] as $scale => $glyph) : ?>
                    <?php $pct = sprintf(__('font_scale_percent'), (int)$scale); ?>
                    <button type="button" class="btn btn-outline-secondary js-font-scale" data-scale="<?= $scale ?>"
                            title="<?= h($scale === '100' ? sprintf(__('font_scale_normal'), $pct) : $pct) ?>"
                            aria-label="<?= h(sprintf(__('font_scale_label'), $pct)) ?>"
                            style="font-size: <?= (int)$scale ?>%;"><?= $glyph ?></button>
                <?php endforeach; ?>
            </div>
            <p class="text-muted" style="margin-top: .5rem; font-size: .9rem;">
                <?= h(__('Applies to this browser.')) ?>
            </p>
        </div>
    </div>
</div>

<?php
