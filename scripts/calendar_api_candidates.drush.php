<?php

/** Administrator-only CLI export; contains environment-specific candidate IDs. */
$storage = \Drupal::entityTypeManager()->getStorage('node');
$ids = $storage->getQuery()->accessCheck(FALSE)->condition('type', 'candidate')->sort('nid')->execute();
$stream = fopen('php://stdout', 'w');
fputcsv($stream, ['candidate_id', 'name', 'published']);
foreach ($storage->loadMultiple($ids) as $node) {
  fputcsv($stream, [(string) $node->id(), $node->label(), $node->isPublished() ? '1' : '0']);
}
