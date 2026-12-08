<?php $fmSelf = $fmSelf ?? 'logs.php'; $fmQ = str_contains($fmSelf, '?') ? '&' : '?'; ?>
<h1><?= h(fm_t('判定ログ')) ?></h1>

<div class="card">
  <form method="get" class="cols" style="align-items:end"><?php if (!empty($fmEmbedTab)): ?><input type="hidden" name="tab" value="<?= h($fmEmbedTab) ?>"><?php endif; ?>
    <div class="row"><label><?= h(fm_t('アカウント')) ?></label>
      <select name="account">
        <option value="0"><?= h(fm_t('すべて')) ?></option>
        <?php foreach ($accounts as $a): ?><option value="<?= (int)$a['id'] ?>" <?= $filterAccount === (int)$a['id'] ? 'selected' : '' ?>><?= h($a['name']) ?></option><?php endforeach; ?>
      </select></div>
    <div class="row"><label><?= h(fm_t('状態')) ?></label>
      <select name="status">
        <option value=""><?= h(fm_t('すべて')) ?></option>
        <option value="pending" <?= $filterStatus === 'pending' ? 'selected' : '' ?>><?= h(fm_t('未判定')) ?></option>
        <option value="keep" <?= $filterStatus === 'keep' ? 'selected' : '' ?>><?= h(fm_t('要')) ?></option>
        <option value="drop" <?= $filterStatus === 'drop' ? 'selected' : '' ?>><?= h(fm_t('不要')) ?></option>
      </select></div>
    <div class="row"><label><?= h(fm_t('キーワード')) ?></label>
      <input type="text" name="q" value="<?= h($filterQ) ?>" placeholder="<?= h(fm_t('スペース区切りでAND検索')) ?>" style="min-width:220px"></div>
    <div class="row"><button class="btn" type="submit"><?= h(fm_t('絞り込む')) ?></button></div>
  </form>
</div>

<div class="card">
  <?php if (!$logs): ?><p class="mut"><?= h(fm_t('該当するログがありません。')) ?></p><?php else: ?>
  <?php
  $embedTabVal = $fmEmbedTab ?? '';
  $renderPager = static function (string $cls = '') use ($totalRows, $page, $totalPages, $pageUrl, $perPage, $filterAccount, $filterStatus, $filterQ, $embedTabVal): void { ?>
  <div class="pager<?= $cls !== '' ? ' ' . $cls : '' ?>">
    <span class="small mut" style="margin-right:8px"><?= fm_t('全 %d 件（%d / %d ページ）', $totalRows, $page, $totalPages) ?></span>
    <?php if ($page > 1): ?><a href="<?= h($pageUrl($page - 1)) ?>">‹ <?= h(fm_t('前')) ?></a><?php endif; ?>
    <?php
      $nums = [1, $totalPages];
      for ($i = $page - 2; $i <= $page + 2; $i++) if ($i >= 1 && $i <= $totalPages) $nums[] = $i;
      $nums = array_values(array_unique($nums)); sort($nums);
      $prev = 0;
      foreach ($nums as $n):
        if ($prev && $n - $prev > 1) echo '<span class="mut">…</span>';
        if ($n === $page) echo '<span class="cur">' . $n . '</span>';
        else echo '<a href="' . h($pageUrl($n)) . '">' . $n . '</a>';
        $prev = $n;
      endforeach;
    ?>
    <?php if ($page < $totalPages): ?><a href="<?= h($pageUrl($page + 1)) ?>"><?= h(fm_t('次')) ?> ›</a><?php endif; ?>
    <form method="get" class="pp-form" style="display:flex;align-items:center;gap:6px;margin-left:auto">
      <?php if ($embedTabVal !== ''): ?><input type="hidden" name="tab" value="<?= h($embedTabVal) ?>"><?php endif; ?>
      <?php if ($filterAccount > 0): ?><input type="hidden" name="account" value="<?= $filterAccount ?>"><?php endif; ?>
      <?php if ($filterStatus !== ''): ?><input type="hidden" name="status" value="<?= h($filterStatus) ?>"><?php endif; ?>
      <?php if ($filterQ !== ''): ?><input type="hidden" name="q" value="<?= h($filterQ) ?>"><?php endif; ?>
      <span class="pp-label" style="white-space:nowrap;font-size:13px"><?= h(fm_t('1ページ')) ?></span>
      <select name="pp" onchange="this.form.submit()" style="font-size:13px;height:30px;padding:2px 6px">
        <?php foreach ([20, 50, 100] as $n): ?><option value="<?= $n ?>" <?= $perPage === $n ? 'selected' : '' ?>)"><?= fm_t('%d件', $n) ?></option><?php endforeach; ?>
      </select>
    </form>
  </div>
  <?php };
  $renderPager('top');
  ?>
  <table class="logtable">
    <colgroup><col style="width:104px"><col style="width:92px"><col><col style="width:30%"><col style="width:104px"><col style="width:60px"><col style="width:17%"></colgroup>
    <tr><th scope="col"><?= h(fm_t('収集日時')) ?></th><th scope="col"><?= h(fm_t('アカウント')) ?></th><th scope="col"><?= h(fm_t('差出人')) ?></th><th scope="col"><?= h(fm_t('件名')) ?></th><th scope="col"><?= h(fm_t('メール日時')) ?></th><th scope="col"><?= h(fm_t('状態')) ?></th><th scope="col"><?= h(fm_t('判定理由')) ?></th></tr>
    <?php foreach ($logs as $l): ?>
    <tr<?= $l['status'] === 'drop' ? ' class="drop"' : '' ?>>
      <td class="small"><?= h(substr((string)$l['collected_at'], 0, 16)) ?></td>
      <td class="small"><?= h($l['account_name']) ?></td>
      <td class="small"><?= h($l['from_addr']) ?></td>
      <td class="small"><?= h($l['subject']) ?></td>
      <td class="small"><?php $md = strtotime((string)$l['mail_date']); ?><?= h($md ? date('Y-m-d H:i', $md) : $l['mail_date']) ?></td>
      <td><?= $badge($l['status']) ?></td>
      <td class="small"><?= h($l['judge_reason'] ?? '') ?></td>
    </tr>
    <?php endforeach; ?>
  </table>
  <?php $renderPager(); ?>
  <?php endif; ?>
</div>