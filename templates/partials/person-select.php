<?php /** Filter by person. @var array<string, string> $people id => name (empty: no filter) @var ?string $person the chosen id @var Closure $e */ ?>
<?php if ($people !== []): ?>
  <select name="person" aria-label="Person">
    <option value="">Everyone</option>
    <?php foreach ($people as $id => $n): ?><option value="<?= $e($id) ?>"<?= (string) $id === $person ? ' selected' : '' ?>><?= $e($n) ?></option><?php endforeach ?>
  </select>
<?php endif ?>
