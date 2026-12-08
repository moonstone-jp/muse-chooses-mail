<p class="mut small"><?= h(fm_t('フォルダごとの扱いを選びます。「監視する」は収集して判定し、不要なら迷惑フォルダへ移動します。「判定だけ」は収集と判定のみで、メールは動きません。「監視しない」は収集もしません。未確認のフォルダは、方針を決めるまで収集だけされます。')) ?></p>
<?php if (!$accounts): ?>
<div class="card"><p class="mut"><?= h(fm_t('アカウントがまだ登録されていません。')) ?></p></div>
<?php endif; ?>
<?php foreach ($accounts as $a): ?>
<div class="card">
  <h2><?= h($a['name']) ?></h2>
  <?php $stF->execute([(int)$a['id']]); $folders = $stF->fetchAll(); ?>
  <?php if (!$folders): ?>
    <p class="mut small"><?= h(fm_t('フォルダ情報がまだありません。初回巡回後に表示されます。')) ?></p>
  <?php else: ?>
  <form method="post" class="fm-ajax" data-act="bulk" data-reload="table" style="margin-bottom:10px">
    <?= fm_csrf_field() ?>
    <input type="hidden" name="account_id" value="<?= (int)$a['id'] ?>">
    <input type="hidden" name="act" value="bulk">
    <div class="actions" style="align-items:center">
      <strong class="small"><?= h(fm_t('一括設定')) ?>:</strong>
      <?php foreach ($POLICIES as $k => $label): ?>
        <label class="small"><input type="radio" name="bulk_policy" value="<?= $k ?>" style="width:auto"> <?= h($label) ?></label>
      <?php endforeach; ?>
      <button class="btn sub sm" type="submit"><?= h(fm_t('全てに反映')) ?></button>
      <span class="save-status small"></span>
    </div>
  </form>
  <form method="post" class="fm-ajax" data-act="save" data-reload="table">
    <?= fm_csrf_field() ?>
    <input type="hidden" name="account_id" value="<?= (int)$a['id'] ?>">
    <input type="hidden" name="act" value="save">
    <div class="row"><label><?= h(fm_t('このアカウントの動作モード')) ?></label>
      <div>
      <?php foreach ($MODES as $k => $label): ?>
        <label class="small" style="display:block"><input type="radio" name="action_mode" value="<?= $k ?>" <?= (($a['action_mode'] ?? 'junk') === $k) ? 'checked' : '' ?> style="width:auto"> <?= h($label) ?></label>
      <?php endforeach; ?>
      </div>

    </div>
    <table>
      <tr><th scope="col"><?= h(fm_t('フォルダ')) ?></th><th scope="col"><?= h(fm_t('件数')) ?></th><th scope="col"><?= h(fm_t('最終巡回')) ?></th><th scope="col"><?= h(fm_t('監視する')) ?></th><th scope="col"><?= h(fm_t('判定だけ')) ?></th><th scope="col"><?= h(fm_t('監視しない')) ?></th></tr>
      <?php foreach ($folders as $f): ?>
      <?php $isNew = ($f['policy'] === 'undecided') && ((int)$f['messages'] > (int)($f['first_messages'] ?? 0)); ?>
      <tr>
        <td><?= h(fm_folder_display((string)$f['folder'])) ?>
          <?php if ($f['policy'] === 'undecided'): ?><span class="badge off"><?= h(fm_t('未確認')) ?></span><?php endif; ?>
          <?php if ($isNew): ?><span class="badge keep"><?= h(fm_t('新着あり')) ?></span><?php endif; ?>
        </td>
        <td class="small"><?= fm_t('%d件', (int)$f['messages']) ?></td>
        <td class="small"><?= h($f['last_run_at'] ?? '—') ?></td>
        <?php foreach (array_keys($POLICIES) as $k): ?>
          <td><input type="radio" name="policy[<?= h((string)$f['folder']) ?>]" value="<?= $k ?>" <?= $f['policy'] === $k ? 'checked' : '' ?> style="width:auto"></td>
        <?php endforeach; ?>
      </tr>
      <?php endforeach; ?>
    </table>
    <div class="actions" style="margin-top:12px;align-items:center">
      <button class="btn" type="submit"><?= h(fm_t('保存する')) ?></button>
      <span class="save-status small"></span>
    </div>
  </form>
  <?php endif; ?>
</div>
<?php endforeach; ?>
