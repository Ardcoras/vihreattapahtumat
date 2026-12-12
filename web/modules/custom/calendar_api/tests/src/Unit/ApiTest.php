<?php

declare(strict_types=1);
namespace Drupal\Tests\calendar_api\Unit;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\calendar_api\Api;
use Drupal\calendar_api\Policy;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class ApiTest extends TestCase {
  private Connection $db;
  private Api $api;
  private object $credential;
  private \Drupal\Core\Authentication\AuthenticationProviderInterface $keyAuth;
  private \Drupal\user\UserInterface $account;
  private const ID = 'b2435684-b412-4b6a-91ec-000000000001';

  protected function setUp(): void {
    $options = ['database' => ':memory:', 'prefix' => '', 'namespace' => 'Drupal\\sqlite\\Driver\\Database\\sqlite', 'driver' => 'sqlite'];
    $pdo = Connection::open($options);
    $this->db = new Connection($pdo, $options);
    foreach (calendar_api_schema() as $name => $definition) { $this->db->schema()->createTable($name, $definition); }
    $this->db->schema()->createTable('candidate_registration', ['fields' => ['id' => ['type' => 'serial', 'not null' => TRUE], 'event' => ['type' => 'int'], 'candidate' => ['type' => 'int']], 'primary key' => ['id'], 'unique keys' => ['pair' => ['event', 'candidate']]]);
    $query = $this->createMock(QueryInterface::class);
    $query->method('accessCheck')->willReturnSelf();
    $query->method('condition')->willReturnSelf();
    $query->method('sort')->willReturnSelf();
    $query->method('execute')->willReturn([]);
    $this->account = $this->createMock(\Drupal\user\UserInterface::class);
    $this->account->method('id')->willReturn(42);
    $this->account->method('isActive')->willReturn(TRUE);
    $this->account->method('isAuthenticated')->willReturn(TRUE);
    $this->account->method('hasPermission')->willReturn(TRUE);
    $this->keyAuth = $this->createMock(\Drupal\Core\Authentication\AuthenticationProviderInterface::class);
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('load')->willReturn($this->account);
    $storage->method('getQuery')->willReturn($query);
    $storage->method('loadMultiple')->willReturn([]);
    $entities = $this->createMock(EntityTypeManagerInterface::class);
    $entities->method('getStorage')->willReturn($storage);
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->willReturnMap([['participation_enabled', TRUE]]);
    $configs = $this->createMock(ConfigFactoryInterface::class);
    $configs->method('get')->willReturn($config);
    $this->api = new Api($this->db, $entities, $configs, $this->keyAuth);
    $this->credential = (object) ['identity' => 'bot', 'district' => 'test'];
    $this->db->insert('calendar_api_scope')->fields(['identity' => 'bot', 'district' => 'test', 'uid' => 42, 'enabled' => 1])->execute();
  }

  private function payload(): array {
    return ['event_id' => 'missing-event', 'candidate_id' => '123', 'registered' => TRUE, 'district' => 'test'];
  }

  public function testPublicDiscoveryWithoutFeatureFlag(): void {
    $controller = new \Drupal\calendar_api\Controller\ApiController($this->api);
    $response = $controller->events(Request::create('https://example.test/api/v1/events?district=09'));
    self::assertSame(200, $response->getStatusCode());
    self::assertSame(['events' => []], json_decode($response->getContent(), TRUE));
  }

  public function testDurableFailureAndRetry(): void {
    $first = $this->api->put(self::ID, $this->payload(), $this->credential);
    self::assertSame('failed', $first['state']);
    self::assertTrue($first['registered']);
    self::assertSame('event_unavailable', $first['error']);
    self::assertSame($first, $this->api->operation(self::ID, $this->credential));
    self::assertSame($first, $this->api->put(self::ID, array_reverse($this->payload(), TRUE), $this->credential));
    self::assertSame(1, (int) $this->db->select('calendar_api_operation')->countQuery()->execute()->fetchField());
  }

  public function testEarlierOperationCanBeRetriedWithoutCampaign(): void {
    $result = $this->api->put(self::ID, $this->payload(), $this->credential);
    $earlier = $this->payload() + ['campaign' => 'EV27'];
    $this->db->update('calendar_api_operation')->fields(['payload' => json_encode($earlier)])->condition('uuid', self::ID)->execute();
    self::assertSame($result, $this->api->put(self::ID, $this->payload(), $this->credential));
    self::assertFalse($this->db->schema()->fieldExists('calendar_api_scope', 'campaign'));
  }

  public function testConflictingRetry(): void {
    $this->api->put(self::ID, $this->payload(), $this->credential);
    $this->expectException(ConflictHttpException::class);
    $this->api->put(self::ID, array_replace($this->payload(), ['registered' => FALSE]), $this->credential);
  }

  public function testUnknownAndCrossIdentity(): void {
    self::assertSame(['id' => self::ID, 'state' => 'not_found'], $this->api->operation(self::ID, $this->credential));
    $this->api->put(self::ID, $this->payload(), $this->credential);
    $other = clone $this->credential;
    $other->identity = 'other';
    $this->expectException(AccessDeniedHttpException::class);
    $this->api->operation(self::ID, $other);
  }

  public function testScopeRejectedBeforePersistence(): void {
    try { $this->api->put(self::ID, array_replace($this->payload(), ['district' => 'other']), $this->credential); self::fail(); }
    catch (AccessDeniedHttpException) { self::assertSame(['id' => self::ID, 'state' => 'not_found'], $this->api->operation(self::ID, $this->credential)); }
  }

  public function testHeaderCredential(): void {
    $request = Request::create('https://example.test/api/v1/candidates/operations/' . self::ID);
    $request->headers->set('api-key', 'test-secret');
    $this->keyAuth->expects(self::exactly(2))->method('authenticate')->willReturnCallback(function ($request) {
      self::assertSame([], $request->query->all());
      self::assertContains($request->headers->get('api-key'), ['test-secret', 'new-secret']);
      return $this->account;
    });
    self::assertSame('bot', $this->api->authenticate($request)->identity);
    $this->api->put(self::ID, $this->payload(), $this->credential);
    // Key rotation is handled by key_auth; account ownership remains stable.
    $request->headers->set('api-key', 'new-secret');
    self::assertSame('failed', $this->api->operation(self::ID, $this->api->authenticate($request))['state']);
  }

  public function testRealKeyAuthProviderIsUsed(): void {
    $keys = $this->createMock(\Drupal\key_auth\KeyAuthInterface::class);
    $keys->expects(self::once())->method('getKey')->willReturn('test-secret');
    $keys->expects(self::once())->method('getUserByKey')->with('test-secret')->willReturn($this->account);
    $keys->expects(self::once())->method('access')->with($this->account)->willReturn(TRUE);
    $provider = new \Drupal\key_auth\Authentication\Provider\KeyAuth($keys);
    $configs = $this->createMock(ConfigFactoryInterface::class);
    $entities = $this->createMock(EntityTypeManagerInterface::class);
    $api = new Api($this->db, $entities, $configs, $provider);
    $request = Request::create('https://example.test/');
    $request->headers->set('api-key', 'test-secret');
    self::assertSame('bot', $api->authenticate($request)->identity);
  }

  public function testInvalidKeyDenied(): void {
    $this->keyAuth->method('authenticate')->willReturn(NULL);
    $request = Request::create('https://example.test/');
    $request->headers->set('api-key', 'invalid');
    $this->expectException(AccessDeniedHttpException::class);
    $this->api->authenticate($request);
  }

  public function testDisabledScopeDenied(): void {
    $this->db->update('calendar_api_scope')->fields(['enabled' => 0])->execute();
    $this->keyAuth->method('authenticate')->willReturn($this->account);
    $request = Request::create('https://example.test/');
    $request->headers->set('api-key', 'test-secret');
    $this->expectException(AccessDeniedHttpException::class);
    $this->api->authenticate($request);
  }

  public function testParticipationPermissionRequired(): void {
    $account = $this->createMock(\Drupal\user\UserInterface::class);
    $account->method('isAuthenticated')->willReturn(TRUE);
    $account->method('hasPermission')->willReturn(FALSE);
    $this->keyAuth->method('authenticate')->willReturn($account);
    $request = Request::create('https://example.test/');
    $request->headers->set('api-key', 'valid-but-not-authorized');
    $this->expectException(AccessDeniedHttpException::class);
    $this->api->authenticate($request);
  }

  public function testQuerySecretRejected(): void {
    $this->expectException(AccessDeniedHttpException::class);
    $this->api->authenticate(Request::create('https://example.test/?api-key=test-secret'));
  }

  public function testRecoveryOfPersistedPending(): void {
    $payload = $this->payload();
    $pending = ['id' => self::ID, 'event_id' => $payload['event_id'], 'candidate_id' => '123', 'registered' => TRUE, 'state' => 'pending'];
    $this->db->insert('calendar_api_operation')->fields(['uuid' => self::ID, 'identity' => 'bot', 'payload' => json_encode($payload), 'result' => json_encode($pending), 'state' => 'pending', 'created' => time(), 'changed' => time()])->execute();
    self::assertSame('pending', $this->api->operation(self::ID, $this->credential)['state']);
    $this->api->recover();
    self::assertSame('failed', $this->api->operation(self::ID, $this->credential)['state']);
  }

  #[\PHPUnit\Framework\Attributes\DataProvider('registrationFieldValues')]
  public function testExistingEventCheckboxDefault(mixed $value, bool $expected): void {
    $field = $this->createMock(\Drupal\Core\Field\FieldItemListInterface::class);
    $field->method('isEmpty')->willReturn($value === NULL);
    $event = $this->createMock(\Drupal\node\NodeInterface::class);
    $event->method('getType')->willReturn('event');
    $event->method('hasField')->with('field_calendar_api_enabled')->willReturn(TRUE);
    $event->method('get')->with('field_calendar_api_enabled')->willReturn($field);
    $eventForm = $this->createMock(\Drupal\Core\Entity\EntityFormInterface::class);
    $eventForm->method('getEntity')->willReturn($event);
    $state = $this->createMock(\Drupal\Core\Form\FormStateInterface::class);
    $state->method('getFormObject')->willReturn($eventForm);
    $form = ['field_calendar_api_enabled' => ['widget' => ['value' => ['#default_value' => (bool) $value]]]];
    calendar_api_form_node_form_alter($form, $state, 'node_event_edit_form');
    self::assertSame($expected, $form['field_calendar_api_enabled']['widget']['value']['#default_value']);
  }

  public static function registrationFieldValues(): iterable {
    yield 'existing event without a stored value' => [NULL, TRUE];
    yield 'explicit disabled integer' => [0, FALSE];
    yield 'explicit disabled string' => ['0', FALSE];
    yield 'explicit enabled' => [1, TRUE];
  }

  public function testRegistrationPolicy(): void {
    self::assertTrue(Policy::open(TRUE, FALSE, TRUE, 200, NULL, 0, 100, 100));
    self::assertFalse(Policy::open(FALSE, FALSE, TRUE, 200, NULL, 0, 0, 100));
    self::assertFalse(Policy::open(TRUE, TRUE, TRUE, 200, NULL, 0, 0, 100));
    self::assertFalse(Policy::open(TRUE, FALSE, FALSE, 200, NULL, 0, 0, 100));
    self::assertFalse(Policy::open(TRUE, FALSE, TRUE, 100, NULL, 0, 0, 100));
    self::assertFalse(Policy::open(TRUE, FALSE, TRUE, 200, 100, 0, 0, 100));
    self::assertFalse(Policy::open(TRUE, FALSE, TRUE, 200, NULL, 1, 1, 100));
  }

  #[\PHPUnit\Framework\Attributes\DataProvider('regionPaths')]
  public function testConfirmedAttendanceAndCancellation(bool $viaMunicipality): void {
    $this->credential->district = '09';
    $this->db->update('calendar_api_scope')->fields(['district' => '09'])->condition('identity', 'bot')->execute();
    $this->db->insert('calendar_api_event_lock')->fields(['event_id' => 1])->execute();
    $field = function ($value) {
      $f = $this->createMock(\Drupal\Core\Field\FieldItemList::class);
      $f->method('__get')->willReturn($value);
      return $f;
    };
    $region = $this->createMock(\Drupal\taxonomy\TermInterface::class);
    $region->method('get')->with('field_official_id')->willReturn($field('09'));
    $regions = $this->createMock(\Drupal\Core\Field\FieldItemList::class);
    $regions->method('getIterator')->willReturnCallback(fn () => new \ArrayIterator([(object) ['entity' => $region]]));
    $place = $this->createMock(\Drupal\taxonomy\TermInterface::class);
    $municipality = $this->createMock(\Drupal\taxonomy\TermInterface::class);
    $municipality->method('hasField')->willReturnCallback(fn ($name) => $name === 'field_regions');
    $municipality->method('get')->with('field_regions')->willReturn($regions);
    $place->method('hasField')->willReturnCallback(fn ($name) => $viaMunicipality ? $name === 'field_municipality' : $name === 'field_regions');
    $place->method('get')->willReturnCallback(fn ($name) => $name === 'field_municipality' ? $field($municipality) : $regions);
    $places = $this->createMock(\Drupal\Core\Field\FieldItemList::class);
    $places->method('getIterator')->willReturnCallback(fn () => new \ArrayIterator([(object) ['entity' => $place]]));
    $event = $this->createMock(\Drupal\node\NodeInterface::class);
    $event->method('id')->willReturn(1);
    $event->method('getType')->willReturn('event');
    $published = TRUE;
    $viewable = TRUE;
    $event->method('isPublished')->willReturnCallback(function () use (&$published) { return $published; });
    $event->method('access')->willReturnCallback(function () use (&$viewable) { return $viewable; });
    $event->method('uuid')->willReturn('event-uuid');
    $event->method('label')->willReturn('Public event');
    $url = $this->createMock(\Drupal\Core\Url::class);
    $url->method('toString')->willReturn('https://example.test/event/1');
    $event->method('toUrl')->willReturn($url);
    $enabled = 1;
    $event->method('get')->willReturnCallback(function ($name) use ($field, $places, &$enabled) { return match ($name) {
      'field_place' => $places,
      'field_calendar_api_enabled' => $field($enabled), 'field_calendar_api_cancelled' => $field(0),
      'field_event_datetime' => $field('2099-01-01T10:00:00'), default => $field(NULL),
    }; });
    $candidate = $this->createMock(\Drupal\node\NodeInterface::class);
    $candidate->method('id')->willReturn(123);
    $candidate->method('getType')->willReturn('candidate');
    $candidate->method('isPublished')->willReturn(TRUE);
    $query = $this->createMock(QueryInterface::class);
    $query->method('accessCheck')->willReturnSelf();
    $query->method('condition')->willReturnSelf();
    $query->method('execute')->willReturn([1]);
    $query->method('sort')->willReturnSelf();
    $nodes = $this->createMock(EntityStorageInterface::class);
    $nodes->method('getQuery')->willReturn($query);
    $nodes->method('loadMultiple')->willReturn([$event]);
    $nodes->method('load')->willReturnCallback(fn ($id) => $id == 1 ? $event : ($id == 42 ? $this->account : $candidate));
    $registrations = $this->createMock(EntityStorageInterface::class);
    $writeFails = FALSE;
    $registrations->method('create')->willReturnCallback(function ($values) use (&$writeFails) {
      $entity = $this->createMock(\Drupal\candidate_registration\CandidateRegistrationInterface::class);
      $entity->method('save')->willReturnCallback(function () use ($values, &$writeFails) {
        $this->db->insert('candidate_registration')->fields(['event' => $values['event'], 'candidate' => $values['candidate']])->execute();
        if ($writeFails) { throw new \RuntimeException('Simulated crash after attendance insert'); }
        return 1;
      });
      return $entity;
    });
    $registrations->method('loadMultiple')->willReturnCallback(fn ($ids) => $ids);
    $registrations->method('delete')->willReturnCallback(function ($ids) {
      $this->db->delete('candidate_registration')->condition('id', $ids, 'IN')->execute();
    });
    $manager = $this->createMock(EntityTypeManagerInterface::class);
    $manager->method('getStorage')->willReturnMap([['node', $nodes], ['user', $nodes], ['candidate_registration', $registrations]]);
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->willReturnMap([['participation_enabled', TRUE]]);
    $configs = $this->createMock(ConfigFactoryInterface::class);
    $configs->method('get')->willReturn($config);
    $api = new Api($this->db, $manager, $configs, $this->keyAuth);
    $enabled = NULL; // Older events have no stored field value.
    self::assertTrue($api->registrationOpen($event));
    $enabled = 0;
    self::assertFalse($api->registrationOpen($event));
    $enabled = '0';
    self::assertFalse($api->registrationOpen($event));
    $enabled = 1;
    $snapshot = $api->events('09');
    self::assertCount(1, $snapshot);
    $controller = new \Drupal\calendar_api\Controller\ApiController($api);
    $details = $controller->event(Request::create('https://example.test/api/v1/events/event-uuid?district=09'), 'event-uuid');
    self::assertSame(200, $details->getStatusCode());
    self::assertTrue($snapshot[0]['public']);
    self::assertArrayNotHasKey('campaign', $snapshot[0]);
    self::assertSame('2099-01-01T12:00:00+02:00', $snapshot[0]['start']);
    self::assertSame([], $api->events('other'));
    self::assertSame([], $api->events('9')); // Codes are strings; leading zeros matter.
    self::assertSame('09', $snapshot[0]['district']);
    $published = FALSE;
    self::assertSame([], $api->events('09'));
    $published = TRUE;
    $viewable = FALSE;
    self::assertSame([], $api->events('09'));
    $viewable = TRUE;
    $payload = array_replace($this->payload(), ['event_id' => 'event-uuid', 'district' => '09']);
    self::assertSame('confirmed', $api->put(self::ID, $payload, $this->credential)['state']);
    // Another UUID setting the same state is also a no-op.
    self::assertSame('confirmed', $api->put('b2435684-b412-4b6a-91ec-000000000002', $payload, $this->credential)['state']);
    self::assertSame(1, (int) $this->db->select('candidate_registration')->countQuery()->execute()->fetchField());
    $published = FALSE; // Withdrawal is still allowed after loss of public visibility.
    $payload['registered'] = FALSE;
    self::assertSame('confirmed', $api->put('b2435684-b412-4b6a-91ec-000000000003', $payload, $this->credential)['state']);
    self::assertSame(0, (int) $this->db->select('candidate_registration')->countQuery()->execute()->fetchField());
    self::assertSame('confirmed', $api->put('b2435684-b412-4b6a-91ec-000000000004', $payload, $this->credential)['state']);
    $published = TRUE;
    $payload['registered'] = TRUE;
    $writeFails = TRUE;
    $crashId = 'b2435684-b412-4b6a-91ec-000000000005';
    try { $api->put($crashId, $payload, $this->credential); self::fail('Crash expected'); }
    catch (\RuntimeException $error) { self::assertStringContainsString('Simulated crash', $error->getMessage()); }
    self::assertSame(0, (int) $this->db->select('candidate_registration')->countQuery()->execute()->fetchField());
    self::assertSame('pending', $api->operation($crashId, $this->credential)['state']);
    $writeFails = FALSE;
    $api->recover();
    self::assertSame('confirmed', $api->operation($crashId, $this->credential)['state']);
    self::assertSame(1, (int) $this->db->select('candidate_registration')->countQuery()->execute()->fetchField());
  }

  public static function regionPaths(): iterable {
    yield 'direct place region' => [FALSE];
    yield 'municipality region' => [TRUE];
  }

  public function testRoutesDoNotReplaceEventCreation(): void {
    $root = dirname(__DIR__, 7);
    $routes = new \Symfony\Component\Routing\RouteCollection();
    foreach (['vihreattapahtumat_api/vihreattapahtumat_api.routing.yml', 'calendar_api/calendar_api.routing.yml'] as $file) {
      foreach (\Symfony\Component\Yaml\Yaml::parseFile($root . '/web/modules/custom/' . $file) as $name => $definition) {
        if (str_starts_with($name, 'calendar_api.') && str_contains($name, 'operation')) {
          self::assertSame(['key_auth'], $definition['options']['_auth']);
          self::assertSame('use candidate participation api', $definition['requirements']['_permission']);
        }
        elseif (str_starts_with($name, 'calendar_api.')) {
          self::assertSame('TRUE', $definition['requirements']['_access']);
          self::assertArrayNotHasKey('_auth', $definition['options']);
        }
        $route = new \Symfony\Component\Routing\Route($definition['path'], $definition['defaults']);
        $route->setMethods($definition['methods']);
        $routes->add($name, $route);
      }
    }
    $context = new \Symfony\Component\Routing\RequestContext();
    $matcher = new \Symfony\Component\Routing\Matcher\UrlMatcher($routes, $context);
    foreach ([['GET', '/api/v1/events', 'calendar_api.events'], ['POST', '/api/v1/events', 'vihreattapahtumat_api.create_events'], ['GET', '/api/v1/events/event-id', 'calendar_api.event'], ['PUT', '/api/v1/candidates/operations/op-id', 'calendar_api.put_operation'], ['GET', '/api/v1/candidates/operations/op-id', 'calendar_api.operation']] as [$method, $path, $expected]) {
      $context->setMethod($method);
      self::assertSame($expected, $matcher->match($path)['_route']);
    }
  }

  public function testApiRoutesBypassRedirectNormalizer(): void {
    $definitions = \Symfony\Component\Yaml\Yaml::parseFile(dirname(__DIR__, 3) . '/calendar_api.routing.yml');
    $routes = new \Symfony\Component\Routing\RouteCollection();
    foreach ($definitions as $name => $definition) {
      $route = new \Symfony\Component\Routing\Route($definition['path'], $definition['defaults']);
      $route->setMethods($definition['methods']);
      $routes->add($name, $route);
    }
    $context = new \Symfony\Component\Routing\RequestContext();
    $context->setMethod('GET');
    $matcher = new \Symfony\Component\Routing\Matcher\UrlMatcher($routes, $context);
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->with('route_normalizer_enabled')->willReturn(TRUE);
    $configs = $this->createMock(ConfigFactoryInterface::class);
    $configs->method('get')->with('redirect.settings')->willReturn($config);
    $generator = $this->createMock(\Drupal\Core\Routing\UrlGeneratorInterface::class);
    $generator->expects(self::never())->method('generateFromRoute');
    $checker = $this->createMock(\Drupal\redirect\RedirectChecker::class);
    $checker->expects(self::never())->method('canRedirect');
    $normalizer = new \Drupal\redirect\EventSubscriber\RouteNormalizerRequestSubscriber(
      $generator, $this->createMock(\Drupal\Core\Path\PathMatcherInterface::class), $configs, $checker,
    );
    foreach (['/api/v1/events', '/api/v1/events/event-id', '/api/v1/candidates/operations/op-id'] as $path) {
      $request = Request::create('https://example.test' . $path . '?district=09');
      $request->attributes->add($matcher->match($path));
      // Match the hosting symptom: original URI has filters but server QUERY_STRING is absent.
      $request->server->remove('QUERY_STRING');
      $event = new \Symfony\Component\HttpKernel\Event\RequestEvent(
        $this->createMock(\Symfony\Component\HttpKernel\HttpKernelInterface::class), $request,
        \Symfony\Component\HttpKernel\HttpKernelInterface::MAIN_REQUEST,
      );
      $normalizer->onKernelRequestRedirect($event);
      self::assertFalse($event->hasResponse());
      self::assertSame(['district' => '09'], $request->query->all());
    }
  }

  public function testWireTypes(): void {
    $this->expectException(BadRequestHttpException::class);
    Policy::payload(array_replace($this->payload(), ['registered' => 'false']));
  }
}
