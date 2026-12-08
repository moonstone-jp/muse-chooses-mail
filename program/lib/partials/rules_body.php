<?php $fmSelf = $fmSelf ?? 'rules.php'; $fmQ = str_contains($fmSelf, '?') ? '&' : '?'; ?>
<h1><?= h(fm_t('フィルタ')) ?></h1>
<p class="mut small"><?= h(fm_t('最初に一致したルールで決まります。')) ?></p>

<div class="card">
  <h2><?= $edit && !empty($edit['id']) ? h(fm_t('ルールを編集')) : h(fm_t('ルールを追加')) ?></h2>
  <form method="post" class="fm-ajax" data-reload="table">
    <?= fm_csrf_field() ?>
    <input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">
    <div class="cols">
      <div class="row"><label><?= h(fm_t('対象フィールド')) ?></label>
        <select name="field"><?php foreach ($fields as $v => $label): ?><option value="<?= $v ?>" <?= (($edit['field'] ?? 'from') === $v) ? 'selected' : '' ?>><?= $label ?></option><?php endforeach; ?></select></div>
      <div class="row"><label><?= h(fm_t('一致の種類')) ?></label>
        <select name="match_type"><?php foreach ($matchTypes as $v => $label): ?><option value="<?= $v ?>" <?= (($edit['match_type'] ?? 'contains') === $v) ? 'selected' : '' ?>><?= $label ?></option><?php endforeach; ?></select></div>
    </div>
    <div class="row"><label><?= h(fm_t('パターン')) ?></label><input type="text" name="pattern" value="<?= h($edit['pattern'] ?? '') ?>" placeholder="<?= h(fm_t('例: spam-example.com / セール / /正規表現/ ')) ?>" required>
<div class="hint"><?= h(fm_t('ふつうは「含む」で十分です。正規表現は /パターン/ の形で書けます。')) ?></div></div>
    <div class="cols">
      <div class="row"><label><?= h(fm_t('判定')) ?></label>
        <select name="action_select"><?php foreach ($actions as $v => $label): ?><option value="<?= $v ?>" <?= (($edit['action'] ?? 'drop') === $v) ? 'selected' : '' ?>><?= $label ?></option><?php endforeach; ?></select></div>
      <div class="row"><label><?= h(fm_t('優先度（小さいほど先に判定）')) ?></label><input type="number" name="priority" value="<?= (int)($edit['priority'] ?? 100) ?>"></div>
    </div>
    <div class="row"><label style="display:inline;font-weight:400;color:var(--ink)"><input type="checkbox" name="enabled" value="1" <?= (!isset($edit['enabled']) || $edit['enabled']) ? 'checked' : '' ?> style="width:auto"> <?= h(fm_t('有効にする')) ?></label></div>
    <div class="actions" style="align-items:center">
      <button class="btn" type="submit" name="mode" value="save"><?= h(fm_t('保存する')) ?></button>
      <span class="save-status small"></span>
      <?php if ($edit && !empty($edit['id'])): ?><a class="btn sub" href="<?= h($fmSelf) ?>"><?= h(fm_t('新規追加に戻る')) ?></a><?php endif; ?>
    </div>
  </form>
</div>

<div class="card">
  <h2><?= h(fm_t('ルール一覧')) ?></h2>
  <?php if (!$rules): ?><p class="mut"><?= h(fm_t('まだルールがありません。')) ?></p><?php else: ?>
  <table>
    <tr><th scope="col"><?= h(fm_t('優先度')) ?></th><th scope="col"><?= h(fm_t('対象')) ?></th><th scope="col"><?= h(fm_t('一致')) ?></th><th scope="col"><?= h(fm_t('パターン')) ?></th><th scope="col"><?= h(fm_t('判定')) ?></th><th scope="col"><?= h(fm_t('状態')) ?></th><th scope="col"><?= h(fm_t('操作')) ?></th></tr>
    <?php foreach ($rules as $r): ?>
    <tr>
      <td><?= (int)$r['priority'] ?></td>
      <td><?= h($fields[$r['field']] ?? $r['field']) ?></td>
      <td class="small"><?= h($matchTypes[$r['match_type']] ?? $r['match_type']) ?></td>
      <td class="small"><code><?= h($r['pattern']) ?></code></td>
      <td><?= $r['action'] === 'keep' ? '<span class="badge keep">' . h(fm_t('要')) . '</span>' : '<span class="badge drop">' . h(fm_t('不要')) . '</span>' ?></td>
      <td><?= $r['enabled'] ? '<span class="badge keep">' . h(fm_t('有効')) . '</span>' : '<span class="badge off">' . h(fm_t('無効')) . '</span>' ?></td>
      <td><div class="actions">
        <a class="btn sub sm" href="<?= h($fmSelf . $fmQ . 'edit=') ?><?= (int)$r['id'] ?>"><?= h(fm_t('編集')) ?></a>
        <form method="post" class="fm-ajax" data-reload="table" style="display:inline"><?= fm_csrf_field() ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn sub sm" name="action" value="toggle"><?= h(fm_t('有効/無効')) ?></button></form>
        <form method="post" class="fm-ajax" data-remove-row="1" style="display:inline" onsubmit="return confirm('<?= h(fm_t('このルールを削除しますか？')) ?>')"><?= fm_csrf_field() ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn danger sm" name="action" value="delete"><?= h(fm_t('削除')) ?></button></form>
      </div></td>
    </tr>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>
</div>