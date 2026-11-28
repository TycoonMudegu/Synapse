<?php
$promo = $editingPromo ?? ['id' => null, 'label' => '', 'enabled' => 1, 'expires_at' => null, 'max_redemptions' => null];
?>
<div class="notice mb-5"><div><strong>Lifetime Synapse Plus</strong><p>Each redemption grants lifetime access without payment. Expiry dates and limits control new redemptions. Disabling a code preserves access already redeemed.</p></div></div>
<section class="panel mb-6" id="promo-form">
    <div class="panel-header"><h2><?= $promo['id'] ? 'Edit promo code' : 'Add a promo code'; ?></h2><?php if ($promo['id']): ?><a class="text-link" href="<?= e(app_url('/admin?tab=promos')); ?>">Add another code</a><?php endif; ?></div>
    <form class="panel-body form-grid" x-data="asyncForm" x-on:submit.prevent="submit($event)" method="post" action="<?= e(app_url('/api/admin/promos' . ($promo['id'] ? '/' . $promo['id'] : ''))); ?>">
        <?= csrf_field(); ?><div class="form-error full-width" role="alert" hidden></div>
        <label>Label<input name="label" required maxlength="150" placeholder="e.g. November invitations" value="<?= e($promo['label']); ?>" /></label>
        <?php if (!$promo['id']): ?>
        <label>Promo code<input name="code" required minlength="4" maxlength="64" pattern="[A-Za-z0-9-]{4,64}" autocomplete="off" spellcheck="false" placeholder="e.g. WELCOME-PLUS" aria-describedby="promo-code-help" /></label>
        <p class="muted full-width" id="promo-code-help">Use 4–64 letters, numbers or hyphens. Codes ignore letter case. Save the code somewhere safe to share; only its label is shown after creation.</p>
        <?php else: ?>
        <p class="muted">The code itself is stored securely and cannot be retrieved or changed. Use the label to identify it.</p>
        <?php endif; ?>
        <label>Expires at (East Africa Time)<input type="datetime-local" name="expires_at" min="1000-01-01T00:00" max="9999-12-31T23:59" value="<?= e($promo['expires_at'] ? substr(str_replace(' ', 'T', $promo['expires_at']), 0, 16) : ''); ?>" aria-describedby="promo-expiry-help" /><small id="promo-expiry-help">Leave blank for no expiry.</small></label>
        <label>Maximum redemptions<input type="number" name="max_redemptions" min="1" max="4294967295" step="1" value="<?= e($promo['max_redemptions']); ?>" placeholder="Unlimited" aria-describedby="promo-limit-help" /><small id="promo-limit-help">Leave blank for unlimited. Each account counts once.</small></label>
        <label class="check-label full-width"><input type="checkbox" name="enabled" value="1" <?= $promo['enabled'] ? 'checked' : ''; ?> />Enable this code for redemption</label>
        <div><button type="submit" class="btn btn-primary"><?= $promo['id'] ? 'Save changes' : 'Create promo code'; ?></button></div>
    </form>
</section>
<section class="panel">
    <div class="panel-header"><h2>Promo codes</h2><a class="text-link" href="<?= e(app_url('/admin?tab=promos')); ?>">Refresh</a></div>
    <div class="table-wrap"><table><thead><tr><th>Label</th><th>Status</th><th>Redemptions</th><th>Expiry (EAT)</th><th>Actions</th></tr></thead><tbody>
    <?php foreach ($promos as $entry): ?>
    <tr>
        <td><strong><?= e($entry['label']); ?></strong><div class="muted">#<?= e($entry['id']); ?> · Created <?= e(short_date($entry['created_at'])); ?></div></td>
        <td><span class="badge"><?= e($entry['status']); ?></span></td>
        <td><?= e($entry['redemption_count']); ?> / <?= $entry['max_redemptions'] === null ? 'Unlimited' : e($entry['max_redemptions']); ?></td>
        <td><?= e($entry['expires_at'] ?: 'No expiry'); ?></td>
        <td><a class="text-link" href="<?= e(app_url('/admin?tab=promos&promo=' . $entry['id'])); ?>">Edit<span class="sr-only"> <?= e($entry['label']); ?></span></a>
            <button type="button" class="btn" x-data="actionButton" x-on:click.prevent="run" data-action="<?= e(app_url('/api/admin/promos/' . $entry['id'] . '/enabled')); ?>" data-payload="<?= e(json_encode(['enabled' => $entry['enabled'] ? 0 : 1])); ?>"><?= $entry['enabled'] ? 'Disable' : 'Enable'; ?><span class="sr-only"> <?= e($entry['label']); ?></span></button></td>
    </tr>
    <?php endforeach; ?>
    <?php if ($promos === []): ?><tr><td colspan="5">No promo codes yet. Create one using the form above.</td></tr><?php endif; ?>
    </tbody></table></div>
</section>
