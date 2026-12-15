<?php

declare(strict_types=1);

/**
 * Creates the supplied Varsinais-Suomi candidate pages, once each.
 *
 * Preview:
 *   vendor/bin/drush php:script scripts/create_candidates.drush.php
 * Create:
 *   CANDIDATES_APPLY=1 vendor/bin/drush php:script scripts/create_candidates.drush.php
 *
 * Requires the candidate bundle and its fields in the active Drupal database.
 * The district field is resolved by label Vaalipiiri; override its machine name
 * with CANDIDATE_DISTRICT_FIELD if necessary. 413 is a taxonomy term ID when the
 * field is a taxonomy reference, otherwise the literal field value.
 */

$candidates = [
  'Heidi Aaltonen',
  'Leena Haanpää',
  'Eelin Hoffström-Cagiran',
  'Arttu Laitinen',
  'Essi Lindberg',
  'Petteri Mäkitalo',
  'Selinä Nera',
  'Konsta Nylander',
  'Saija Porramo',
  'Maria Rantanen',
  'Niina Ratilainen',
  'Kari Saarinen',
  'Amalia Skarp Ruonakoski',
  'Terhi Vörlund-Wallenius',
  'Aliisa Wahlsten',
  'Konsta Weber',
];
$url = 'https://varsinaissuomenvihreat.fi/eduskuntavaaliehdokkaamme/';
$district = '413';
$apply = getenv('CANDIDATES_APPLY') === '1';
$manager = \Drupal::entityTypeManager();
if (!$manager->getStorage('node_type')->load('candidate')) {
  throw new RuntimeException('Candidate content type is missing from active configuration.');
}
$fields = \Drupal::service('entity_field.manager')->getFieldDefinitions('node', 'candidate');
if (!isset($fields['field_candidate_url']) || $fields['field_candidate_url']->getType() !== 'link') {
  throw new RuntimeException('Expected field_candidate_url link field on the candidate bundle.');
}
$district_field = getenv('CANDIDATE_DISTRICT_FIELD');
if (!$district_field) {
  $matches = [];
  foreach ($fields as $name => $definition) {
    if (mb_strtolower(trim((string) $definition->getLabel())) === 'vaalipiiri') {
      $matches[] = $name;
    }
  }
  if (count($matches) !== 1) {
    throw new RuntimeException('Could not uniquely resolve Vaalipiiri. Set CANDIDATE_DISTRICT_FIELD to its machine name.');
  }
  $district_field = $matches[0];
}
if (!isset($fields[$district_field])) {
  throw new RuntimeException('Unknown candidate district field: ' . $district_field);
}
$definition = $fields[$district_field];
if ($definition->getType() === 'entity_reference' && $definition->getSetting('target_type') === 'taxonomy_term') {
  $term = $manager->getStorage('taxonomy_term')->load((int) $district);
  if (!$term) { throw new RuntimeException('Vaalipiiri taxonomy term 413 does not exist.'); }
  $district_value = ['target_id' => (int) $district];
  $district_property = 'target_id';
  fwrite(STDOUT, "Vaalipiiri: {$district_field} = {$term->label()} (term ID 413)\n");
}
elseif (in_array($definition->getType(), ['string', 'integer', 'list_string', 'list_integer'], TRUE)) {
  $district_value = ['value' => $district];
  $district_property = 'value';
  fwrite(STDOUT, "Vaalipiiri: {$district_field} = 413\n");
}
else {
  throw new RuntimeException('Unsupported Vaalipiiri field type: ' . $definition->getType());
}

// Match existing pages without changing their publication, maintainer or profile data.
$storage = $manager->getStorage('node');
$owner = \Drupal::currentUser()->id() ?: 1;
if (!$manager->getStorage('user')->load($owner)) {
  throw new RuntimeException('No valid page owner; run Drush as the intended author.');
}
$pending = [];
foreach ($candidates as $name) {
  $ids = $storage->getQuery()->accessCheck(FALSE)->condition('type', 'candidate')->condition('title', $name)->execute();
  if (count($ids) > 1) { throw new RuntimeException('Multiple existing candidate pages named ' . $name); }
  if ($ids) {
    $existing = $storage->load(reset($ids));
    if ((string) $existing->get($district_field)->{$district_property} !== $district || $existing->get('field_candidate_url')->uri !== $url) {
      throw new RuntimeException('Existing page has different district or URL: ' . $name . ' (node ' . $existing->id() . '). Resolve it before creating the batch.');
    }
    fwrite(STDOUT, 'EXISTS ' . $existing->id() . ' ' . $name . "\n");
    continue;
  }
  $node = $storage->create([
    'type' => 'candidate', 'title' => $name, 'langcode' => 'fi',
    'status' => 1, 'uid' => $owner,
    'field_candidate_url' => ['uri' => $url], $district_field => $district_value,
  ]);
  $violations = $node->validate();
  if ($violations->count()) {
    $messages = [];
    foreach ($violations as $violation) { $messages[] = $violation->getPropertyPath() . ': ' . $violation->getMessage(); }
    throw new RuntimeException($name . ': ' . implode('; ', $messages));
  }
  $pending[] = $node;
  fwrite(STDOUT, 'CREATE ' . $name . "\n");
}
if (!$apply) {
  fwrite(STDOUT, 'Preview only: ' . count($pending) . " new pages. Set CANDIDATES_APPLY=1 to create them.\n");
  return;
}
$lock = \Drupal::lock();
if (!$lock->acquire('create_varsinais_suomi_candidates', 300)) {
  throw new RuntimeException('Another candidate import is running.');
}
$transaction = \Drupal::database()->startTransaction();
$created = [];
try {
  foreach ($pending as $node) {
    // Recheck after acquiring the import lock, preventing duplicate concurrent runs.
    if ($storage->getQuery()->accessCheck(FALSE)->condition('type', 'candidate')->condition('title', $node->label())->execute()) {
      throw new RuntimeException('Candidate appeared during the import: ' . $node->label() . '. Rerun the script.');
    }
    $node->save();
    $created[] = ['id' => $node->id(), 'name' => $node->label()];
  }
  unset($transaction);
}
catch (Throwable $error) {
  $transaction->rollBack();
  throw $error;
}
finally {
  $lock->release('create_varsinais_suomi_candidates');
}
foreach ($created as $candidate) { fwrite(STDOUT, 'CREATED ' . $candidate['id'] . ' ' . $candidate['name'] . "\n"); }
fwrite(STDOUT, 'Created ' . count($created) . " published candidate pages.\n");
