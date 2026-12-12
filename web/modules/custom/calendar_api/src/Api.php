<?php

declare(strict_types=1);

namespace Drupal\calendar_api;

use Drupal\Core\Authentication\AuthenticationProviderInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\IntegrityConstraintViolationException;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\node\NodeInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

final class Api {
  public function __construct(private readonly Connection $db, private readonly EntityTypeManagerInterface $entities, private readonly ConfigFactoryInterface $configs, private readonly AuthenticationProviderInterface $keyAuth) {}

  public function requireDiscovery(): void {
    if (!$this->configs->get('calendar_api.settings')->get('discovery_enabled')) {
      throw new NotFoundHttpException();
    }
  }

  public function authenticate(Request $request): object {
    if (!$request->isSecure()) {
      throw new AccessDeniedHttpException('HTTPS required.');
    }
    if ($request->headers->get('api-key', '') === '') {
      throw new AccessDeniedHttpException('An api-key header is required.');
    }
    // Delegate credential validation to key_auth, without its query-string fallback.
    $headerOnly = clone $request;
    $headerOnly->query = new \Symfony\Component\HttpFoundation\InputBag();
    $account = $this->keyAuth->authenticate($headerOnly);
    if (!$account || !$account->isAuthenticated() || !$account->hasPermission('use candidate participation api')) {
      throw new AccessDeniedHttpException('Invalid credential or missing participation permission.');
    }
    $credential = $this->db->select('calendar_api_scope', 'c')->fields('c')->condition('uid', $account->id())->condition('enabled', 1)->execute()->fetchObject();
    if (!$credential) {
      throw new AccessDeniedHttpException('No enabled participation scope.');
    }
    return $credential;
  }

  public function inScope(NodeInterface $node, string $district, string $campaign): bool {
    if ($node->getType() !== 'event' || $campaign === '' || $node->get('field_calendar_api_campaign')->value !== $campaign) {
      return FALSE;
    }
    $map = $this->configs->get('calendar_api.settings')->get('district_regions') ?? [];
    $allowed = array_map('strval', $map[$district] ?? []);
    if (!$allowed) {
      return FALSE;
    }
    foreach ($node->get('field_place') as $reference) {
      $place = $reference->entity;
      if (!$place) { continue; }
      $municipality = $place->hasField('field_municipality') ? $place->get('field_municipality')->entity : NULL;
      foreach ([$place, $municipality] as $location) {
        if (!$location || !$location->hasField('field_regions')) { continue; }
        foreach ($location->get('field_regions') as $region) {
          if ($region->entity && in_array((string) $region->entity->get('field_official_id')->value, $allowed, TRUE)) { return TRUE; }
        }
      }
    }
    return FALSE;
  }

  public function publicEvent(NodeInterface $node): bool {
    return $node->isPublished() && $node->access('view', new AnonymousUserSession());
  }

  public function events(string $district, string $campaign): array {
    $storage = $this->entities->getStorage('node');
    $ids = $storage->getQuery()->accessCheck(FALSE)->condition('type', 'event')->condition('status', 1)->condition('field_calendar_api_campaign', $campaign)->sort('nid')->execute();
    $events = [];
    foreach ($storage->loadMultiple($ids) as $node) {
      if ($this->publicEvent($node) && $this->inScope($node, $district, $campaign)) {
        $events[] = $this->serialize($node, $district, $campaign);
      }
    }
    return $events;
  }

  private function loadEvent(string $uuid): ?NodeInterface {
    $storage = $this->entities->getStorage('node');
    $ids = $storage->getQuery()->accessCheck(FALSE)->condition('type', 'event')->condition('uuid', $uuid)->execute();
    if (!$ids) { return NULL; }
    $storage->resetCache($ids);
    return $storage->load(reset($ids));
  }

  public function event(string $id, string $district, string $campaign): array {
    $node = $this->loadEvent($id);
    if (!$node || !$this->publicEvent($node) || !$this->inScope($node, $district, $campaign)) { throw new NotFoundHttpException(); }
    return $this->serialize($node, $district, $campaign);
  }

  private function timestamp(?string $date): ?int {
    if (!$date) { return NULL; }
    return (new \DateTimeImmutable($date, new \DateTimeZone('UTC')))->getTimestamp();
  }

  private function count(NodeInterface $event): int {
    return count($this->db->select('candidate_registration', 'r')->fields('r', ['id'])->condition('event', $event->id())->forUpdate()->execute()->fetchCol());
  }

  public function registrationOpen(NodeInterface $event): bool {
    return Policy::open($this->publicEvent($event), (bool) $event->get('field_calendar_api_cancelled')->value, ($event->get('field_calendar_api_enabled')->value === NULL || (bool) $event->get('field_calendar_api_enabled')->value),
      $this->timestamp($event->get('field_event_datetime')->value) ?? 0, $this->timestamp($event->get('field_calendar_api_deadline')->value),
      (int) $event->get('field_calendar_api_capacity')->value, $this->count($event), time());
  }

  public function location(NodeInterface $event): string {
    $places = [];
    foreach ($event->get('field_place') as $reference) {
      $place = $reference->entity;
      if (!$place || !$place->access('view', new AnonymousUserSession())) { continue; }
      $parts = [$place->label()];
      if ($place->hasField('field_street_address')) { $parts[] = $place->get('field_street_address')->value; }
      if ($place->hasField('field_municipality') && $place->get('field_municipality')->entity && $place->get('field_municipality')->entity->access('view', new AnonymousUserSession())) { $parts[] = $place->get('field_municipality')->entity->label(); }
      $places[] = implode(', ', array_filter($parts));
    }
    return implode('; ', $places);
  }

  private function serialize(NodeInterface $event, string $district, string $campaign): array {
    $format = static fn (?int $timestamp) => $timestamp === NULL ? NULL : (new \DateTimeImmutable('@' . $timestamp))->setTimezone(new \DateTimeZone('Europe/Helsinki'))->format(DATE_ATOM);
    $start = $format($this->timestamp($event->get('field_event_datetime')->value));
    if ($start === NULL) { throw new \UnexpectedValueException('Calendar API event has no start time.'); }
    if (mb_strlen($event->label()) > 256 || mb_strlen($this->location($event)) > 1000) {
      throw new \UnexpectedValueException('Calendar API event exceeds contract text limits.');
    }
    return ['id' => $event->uuid(), 'title' => $event->label(), 'start' => $start, 'location' => $this->location($event),
      'url' => $event->toUrl('canonical', ['absolute' => TRUE, 'https' => TRUE])->toString(), 'district' => $district, 'campaign' => $campaign,
      'status' => $event->get('field_calendar_api_cancelled')->value ? 'cancelled' : 'scheduled', 'public' => TRUE,
      'registration_open' => $this->registrationOpen($event), 'registration_closes' => $format($this->timestamp($event->get('field_calendar_api_deadline')->value))];
  }

  /** Must be called inside a transaction, including EntityStorage save/delete. */
  public function lockEvent(int $id): void {
    $row = $this->db->select('calendar_api_event_lock', 'l')->fields('l')->condition('event_id', $id)->forUpdate()->execute()->fetchField();
    if ($row === FALSE) { throw new \RuntimeException('Calendar API event lock row missing; run database updates.'); }
  }

  private function credentialScope(array $payload, object $credential): void {
    if ($payload['district'] !== $credential->district || $payload['campaign'] !== $credential->campaign) { throw new AccessDeniedHttpException('Outside credential scope.'); }
  }

  public function operation(string $uuid, object $credential): array {
    $uuid = Policy::uuid($uuid);
    $row = $this->db->select('calendar_api_operation', 'o')->fields('o')->condition('uuid', $uuid)->execute()->fetchObject();
    if (!$row) { return ['id' => $uuid, 'state' => 'not_found']; }
    if ($row->identity !== $credential->identity) { throw new AccessDeniedHttpException(); }
    $this->credentialScope(json_decode($row->payload, TRUE, 16, JSON_THROW_ON_ERROR), $credential);
    return json_decode($row->result, TRUE, 16, JSON_THROW_ON_ERROR);
  }

  public function put(string $uuid, mixed $input, object $credential): array {
    $uuid = Policy::uuid($uuid);
    $payload = Policy::payload($input);
    $this->credentialScope($payload, $credential);
    $encoded = json_encode($payload, JSON_THROW_ON_ERROR);
    $existing = $this->operation($uuid, $credential);
    if ($existing['state'] !== 'not_found') {
      $old = $this->db->select('calendar_api_operation', 'o')->fields('o', ['payload'])->condition('uuid', $uuid)->execute()->fetchField();
      if ($old !== $encoded) { throw new ConflictHttpException('UUID already has another payload.'); }
      return $existing;
    }
    if (!$this->configs->get('calendar_api.settings')->get('participation_enabled')) { throw new ServiceUnavailableHttpException(NULL, 'Participation disabled.'); }
    $result = ['id' => $uuid] + array_intersect_key($payload, array_flip(['event_id', 'candidate_id', 'registered'])) + ['state' => 'pending'];
    $transaction = $this->db->startTransaction();
    try {
      $this->db->insert('calendar_api_operation')->fields(['uuid' => $uuid, 'identity' => $credential->identity, 'payload' => $encoded, 'result' => json_encode($result, JSON_THROW_ON_ERROR), 'state' => 'pending', 'created' => time(), 'changed' => time()])->execute();
      unset($transaction);
    }
    catch (IntegrityConstraintViolationException) {
      $transaction->rollBack();
      unset($transaction);
      return $this->put($uuid, $payload, $credential);
    }
    return $this->process($uuid);
  }

  /** Pending is durable before processing; cron resumes interrupted transactions. */
  public function process(string $uuid): array {
    $raw = $this->db->select('calendar_api_operation', 'o')->fields('o', ['payload'])->condition('uuid', $uuid)->execute()->fetchField();
    if ($raw === FALSE) { throw new \RuntimeException('Missing accepted operation.'); }
    $initial_event = $this->loadEvent(json_decode($raw, TRUE, 16, JSON_THROW_ON_ERROR)['event_id']);
    $transaction = $this->db->startTransaction();
    try {
      $row = $this->db->select('calendar_api_operation', 'o')->fields('o')->condition('uuid', $uuid)->forUpdate()->execute()->fetchObject();
      if (!$row) { throw new \RuntimeException('Missing accepted operation.'); }
      $result = json_decode($row->result, TRUE, 16, JSON_THROW_ON_ERROR);
      if ($row->state !== 'pending') { unset($transaction); return $result; }
      $payload = json_decode($row->payload, TRUE, 16, JSON_THROW_ON_ERROR);
      if ($initial_event) { $this->lockEvent((int) $initial_event->id()); }
      $credential = $this->db->select('calendar_api_scope', 'c')->fields('c')->condition('identity', $row->identity)->condition('enabled', 1)->execute()->fetchObject();
      $account = $credential ? $this->entities->getStorage('user')->load($credential->uid) : NULL;
      $event = $this->loadEvent($payload['event_id']);
      $reason = NULL;
      if (!$credential || !$account || !$account->isActive() || !$account->hasPermission('use key authentication') || !$account->hasPermission('use candidate participation api') || $credential->district !== $payload['district'] || $credential->campaign !== $payload['campaign']) { $reason = 'credential_revoked'; }
      elseif (!$event) { $reason = 'event_unavailable'; }
      else {
        $this->lockEvent((int) $event->id());
        $event = $this->loadEvent($payload['event_id']);
        $candidate = ctype_digit($payload['candidate_id']) ? $this->entities->getStorage('node')->load((int) $payload['candidate_id']) : NULL;
        if (!$event || !$this->inScope($event, $payload['district'], $payload['campaign'])) { $reason = 'event_out_of_scope'; }
        elseif (!$candidate instanceof NodeInterface || $candidate->getType() !== 'candidate' || !$candidate->isPublished()) { $reason = 'candidate_ineligible'; }
        else {
          $storage = $this->entities->getStorage('candidate_registration');
          $ids = $this->db->select('candidate_registration', 'r')->fields('r', ['id'])->condition('event', $event->id())->condition('candidate', $candidate->id())->forUpdate()->execute()->fetchCol();
          if ($payload['registered'] && !$this->publicEvent($event)) { $reason = 'event_unavailable'; }
          elseif ($payload['registered'] && !$ids && !$this->registrationOpen($event)) { $reason = 'registration_closed'; }
          elseif ($payload['registered'] && !$ids) { $storage->create(['event' => $event->id(), 'candidate' => $candidate->id(), 'uid' => 0])->save(); }
          elseif (!$payload['registered'] && $ids) { $storage->delete($storage->loadMultiple($ids)); }
        }
      }
      $result['state'] = $reason === NULL ? 'confirmed' : 'failed';
      if ($reason !== NULL) { $result['error'] = $reason; }
      $this->db->update('calendar_api_operation')->fields(['state' => $result['state'], 'result' => json_encode($result, JSON_THROW_ON_ERROR), 'changed' => time()])->condition('uuid', $uuid)->execute();
      unset($transaction);
      return $result;
    }
    catch (\Throwable $error) {
      $transaction->rollBack();
      throw $error;
    }
  }

  public function recover(): void {
    if (!$this->configs->get('calendar_api.settings')->get('participation_enabled')) { return; }
    $ids = $this->db->select('calendar_api_operation', 'o')->fields('o', ['uuid'])->condition('state', 'pending')->orderBy('created')->range(0, 100)->execute()->fetchCol();
    foreach ($ids as $uuid) {
      try { $this->process($uuid); }
      catch (\Throwable $error) { \Drupal::logger('calendar_api')->error('Pending operation @id: @error', ['@id' => $uuid, '@error' => $error->getMessage()]); }
    }
  }
}
