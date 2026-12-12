<?php

/** Assign authorization scope to an existing key_auth user; does not manage keys. */
$identity = getenv('CALENDAR_API_IDENTITY');
$district = getenv('CALENDAR_API_DISTRICT');
$uid = getenv('CALENDAR_API_UID');
if (!$identity || !$district || strlen($identity) > 100 || strlen($district) > 100 || !$uid || !ctype_digit($uid)) {
  throw new RuntimeException('Provide CALENDAR_API_IDENTITY, CALENDAR_API_DISTRICT and CALENDAR_API_UID.');
}
$account = \Drupal::entityTypeManager()->getStorage('user')->load((int) $uid);
if (!$account || !$account->isActive() || !$account->hasPermission('use key authentication') || !$account->hasPermission('use candidate participation api')) {
  throw new RuntimeException('Select an active key_auth user with the candidate participation API permission.');
}
$map = \Drupal::config('calendar_api.settings')->get('district_regions') ?? [];
if (empty($map[$district])) { throw new RuntimeException('Configure this district region mapping first.'); }
$db = \Drupal::database();
$existing = $db->select('calendar_api_scope', 'c')->fields('c')->condition('identity', $identity)->execute()->fetchObject();
if ($existing && ((int) $existing->uid !== (int) $uid || $existing->district !== $district)) {
  throw new RuntimeException('Identity account and scope are immutable. Use a new identity for a different scope.');
}
$db->merge('calendar_api_scope')->key('identity', $identity)->fields(['uid' => (int) $uid, 'district' => $district, 'enabled' => 1])->execute();
fwrite(STDOUT, "Participation scope assigned. Manage the user's API key through key_auth.\n");
