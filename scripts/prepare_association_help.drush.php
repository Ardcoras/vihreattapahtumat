<?php

declare(strict_types=1);

/**
 * Prepares unpublished review copies. Never updates /ohje or its live menu link.
 * Preview plan: drush php:script scripts/prepare_association_help.drush.php
 * Save drafts: HELP_PAGES_APPLY=1 drush php:script scripts/prepare_association_help.drush.php
 */
$root = dirname(__DIR__);
$pages = [
  'landing' => ['Tapahtumakalenteri yhdistyksille', '/ohje', 'landing.html'],
  'instructions' => ['Tapahtumakalenterin käyttöohjeet', '/kayttoohje', 'instructions.html'],
];
$manager = \Drupal::entityTypeManager();
$fields = \Drupal::service('entity_field.manager')->getFieldDefinitions('node', 'page');
if (!isset($fields['field_body'])) { throw new RuntimeException('Expected page.field_body.'); }
$format = \Drupal\filter\Entity\FilterFormat::load('formatted_text');
if (!$format || !$format->status() || !isset($format->filters()->getConfiguration()['filter_html'])) {
  throw new RuntimeException('Expected enabled formatted_text format with filter_html.');
}
$state = \Drupal::state();
$storage = $manager->getStorage('node');
$drafts = [];
foreach ($pages as $key => [$title, $alias, $file]) {
  $body = file_get_contents($root . '/doc/association-help/' . $file);
  if ($body === FALSE || str_contains($body, '<h1')) { throw new RuntimeException('Invalid body fragment: ' . $file); }
  $id = $state->get('association_help.draft.' . $key);
  $node = $id ? $storage->load($id) : NULL;
  if ($id && (!$node || $node->getType() !== 'page' || $node->isPublished())) {
    throw new RuntimeException('Saved draft is missing, published or not a page. Review it manually; refusing to overwrite.');
  }
  $drafts[$key] = [$node, $title, $body];
  fwrite(STDOUT, ($id ? 'UPDATE DRAFT ' . $id : 'NEW DRAFT') . " {$title}; publication destination {$alias}\n");
}
if (getenv('HELP_PAGES_APPLY') !== '1') {
  fwrite(STDOUT, "Preview only. HELP_PAGES_APPLY=1 creates unpublished copies with no aliases or menu changes.\n");
  return;
}

// Add only the semantic elements/attributes needed by these edited pages. Keep
// HTML filtering enabled and preserve all existing rules and permissions.
$filters = $format->filters()->getConfiguration();
$allowed = $filters['filter_html']['settings']['allowed_html'];
foreach (['p' => ['class'], 'a' => ['class', 'href'], 'ul' => ['class'], 'ol' => ['class'], 'div' => ['class'], 'section' => ['class', 'id'], 'nav' => ['aria-label'], 'span' => ['class', 'aria-hidden'], 'pre' => ['tabindex'], 'code' => []] as $tag => $attributes) {
  $pattern = '/<' . $tag . '\b([^>]*)>/i';
  if (preg_match($pattern, $allowed)) {
    $allowed = preg_replace_callback($pattern, static function ($match) use ($tag, $attributes) {
      $existing = trim($match[1]);
      foreach ($attributes as $attribute) {
        if (!preg_match('/(?:^|\s)' . preg_quote($attribute, '/') . '(?:\s|=|$)/', $existing)) {
          $existing .= ' ' . $attribute;
        }
      }
      return '<' . $tag . ' ' . trim($existing) . '>';
    }, $allowed);
  }
  else { $allowed .= ' <' . $tag . ($attributes ? ' ' . implode(' ', $attributes) : '') . '>'; }
}
$filters['filter_html']['settings']['allowed_html'] = $allowed;
$format->set('filters', $filters)->save();

$owner = \Drupal::currentUser()->id() ?: 1;
if (!$manager->getStorage('user')->load($owner)) { throw new RuntimeException('No valid page author.'); }
$transaction = \Drupal::database()->startTransaction();
try {
  foreach ($drafts as $key => [$node, $title, $body]) {
    $node ??= $storage->create(['type' => 'page', 'langcode' => 'fi', 'uid' => $owner]);
    $node->setTitle($title);
    $node->setUnpublished();
    $node->set('field_body', ['value' => $body, 'format' => 'formatted_text']);
    $node->setNewRevision(TRUE);
    $node->setRevisionLogMessage('Yhdistyssivujen julkaisematon tarkistusversio.');
    // Deliberately do not assign aliases or change existing published pages.
    $node->save();
    $state->set('association_help.draft.' . $key, $node->id());
    fwrite(STDOUT, 'REVIEW /node/' . $node->id() . ' ' . $title . "\n");
  }
  unset($transaction);
}
catch (Throwable $error) { $transaction->rollBack(); throw $error; }
fwrite(STDOUT, "Drafts saved. Follow doc/association-help/README.md for review and later publication.\n");
