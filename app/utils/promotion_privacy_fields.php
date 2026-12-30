<?php

use CampusDrive\Infrastructure\Database\PromotionRepository;

/*
 * Fields of the privacy form (description, visibility, join policy), shared by ambassador.php and
 * admin_promotion.php. Each page writes its own <form>, CSRF token and promotion_id around them.
 * Expects $privacyPromotion: the promotion's row.
 */
$privacyEscape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
$privacyVisibility = (string) $privacyPromotion['visibility'];
$privacyJoinPolicy = (string) $privacyPromotion['join_policy'];
?>
<div class="mb-3">
    <label class="form-label" for="promotion-description"><?= t('promotion_description') ?></label>
    <textarea class="form-control" id="promotion-description" name="description" rows="3" maxlength="<?= PromotionRepository::DESCRIPTION_MAX_LENGTH ?>"><?= $privacyEscape((string) ($privacyPromotion['description'] ?? '')) ?></textarea>
    <div class="form-text"><?= t('promotion_description_help') ?></div>
</div>
<fieldset class="mb-3">
    <legend class="form-label fs-6"><?= t('promotion_visibility') ?></legend>
    <?php foreach ([PromotionRepository::VISIBILITY_HIDDEN, PromotionRepository::VISIBILITY_VISIBLE] as $option): ?>
        <div class="form-check">
            <input class="form-check-input" type="radio" name="visibility" id="visibility-<?= $option ?>" value="<?= $option ?>" <?= $privacyVisibility === $option ? 'checked' : '' ?>>
            <label class="form-check-label" for="visibility-<?= $option ?>"><?= t('visibility_' . $option) ?></label>
        </div>
    <?php endforeach; ?>
</fieldset>
<fieldset class="mb-3">
    <legend class="form-label fs-6"><?= t('promotion_join_policy') ?></legend>
    <?php foreach ([PromotionRepository::JOIN_INVITE, PromotionRepository::JOIN_REQUEST, PromotionRepository::JOIN_OPEN] as $option): ?>
        <div class="form-check">
            <input class="form-check-input" type="radio" name="join_policy" id="join-<?= $option ?>" value="<?= $option ?>" <?= $privacyJoinPolicy === $option ? 'checked' : '' ?>>
            <label class="form-check-label" for="join-<?= $option ?>"><?= t('join_policy_' . $option) ?></label>
        </div>
    <?php endforeach; ?>
    <div class="form-text"><?= t('promotion_hidden_invite_only') ?></div>
</fieldset>
