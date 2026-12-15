<?php

declare(strict_types=1);

namespace Drupal\Tests\ical\Unit;

use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\ConditionInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Entity\Query\QueryException;
use Drupal\Core\Entity\Query\Sql\Condition;
use Drupal\Core\Field\EntityReferenceFieldItemListInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\Url;
use Drupal\ical\Controller\IcalController;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests repeated filters using real requests and generated calendar responses.
 */
#[Group('ical')]
class IcalControllerTest extends TestCase {

  /**
   * Tests matching any supplied filter value, including indirect references.
   */
  #[DataProvider('feedFilters')]
  public function testFeedFilters(string $query_string, array $expected_ids, bool $parent_field_exists = TRUE): void {
    $query = $this->createMock(QueryInterface::class);
    $conditions = new Condition('AND', $query);
    $query->method('condition')->willReturnCallback(function ($field, $value = NULL, $operator = NULL) use ($query, $conditions) {
      $conditions->condition($field, $value, $operator);
      return $query;
    });
    $query->expects(self::once())->method('accessCheck')->with(TRUE)->willReturnSelf();
    $query->expects(self::once())->method('addMetaData')
      ->with('account', self::isInstanceOf(AnonymousUserSession::class))->willReturnSelf();
    $query->method('orConditionGroup')->willReturnCallback(fn () => new Condition('OR', $query));

    // Each event exercises a different reference path for the same filters.
    $rows = [
      1 => [
        'type' => 'event',
        'status' => 1,
        'field_place.entity:taxonomy_term.field_regions.entity:taxonomy_term.field_official_id' => '1',
        'field_place.entity:taxonomy_term.field_official_id' => '11',
        'field_event_organiser.entity:node.field_official_id' => 101,
      ],
      2 => [
        'type' => 'event',
        'status' => 1,
        'field_place.entity:taxonomy_term.field_municipality.entity:taxonomy_term.field_regions.entity:taxonomy_term.field_official_id' => '2',
        'field_place.entity:taxonomy_term.field_municipality.entity:taxonomy_term.field_official_id' => '12',
        'field_event_organiser.entity:node.field_parent_organisation.entity:node.field_official_id' => 102,
      ],
      3 => [
        'type' => 'event',
        'status' => 1,
        'field_place.entity:taxonomy_term.field_regions.entity:taxonomy_term.field_official_id' => '3',
        'field_place.entity:taxonomy_term.field_official_id' => '13',
        'field_event_organiser.entity:node.field_official_id' => 103,
      ],
      4 => ['type' => 'event', 'status' => 0],
      5 => ['type' => 'event', 'status' => 1],
    ];
    $query->method('execute')->willReturnCallback(fn () => array_keys(array_filter(
      $rows, fn (array $row) => $this->matchesRow($conditions, $row, $parent_field_exists),
    )));

    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('getQuery')->willReturn($query);
    $storage->method('loadMultiple')->willReturnCallback(function (array $ids) {
      return array_map(fn (int $id) => $this->eventNode($id), $ids);
    });
    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $entity_type_manager->method('getStorage')->with('node')->willReturn($storage);
    $entity_field_manager = $this->createMock(EntityFieldManagerInterface::class);
    $entity_field_manager->method('getFieldDefinitions')->with('node', 'organisation')
      ->willReturn($parent_field_exists ? ['field_parent_organisation' => new \stdClass()] : []);

    $response = (new IcalController($entity_type_manager, $entity_field_manager))->getIcal(Request::create('/events.ics?' . $query_string));

    self::assertSame(200, $response->getStatusCode());
    self::assertSame('text/calendar; charset=utf-8', $response->headers->get('Content-Type'));
    self::assertSame('*', $response->headers->get('Access-Control-Allow-Origin'));
    preg_match_all('/SUMMARY:Event (\d+)/', $response->getContent(), $matches);
    self::assertSame(array_map('strval', $expected_ids), $matches[1]);
  }

  /**
   * Request strings and the events they should include.
   */
  public static function feedFilters(): iterable {
    yield 'unfiltered' => ['', [1, 2, 3]];
    yield 'single region' => ['region=1', [1]];
    yield 'repeated region' => ['region=1&region=2', [1, 2]];
    yield 'reverse order' => ['region=2&region=1', [1, 2]];
    yield 'duplicate values' => ['region=1&region=2&region=1', [1, 2]];
    yield 'array notation' => ['region[]=1&region[]=2', [1, 2]];
    yield 'encoded array notation' => ['region%5B%5D=1&region%5B%5D=2', [1, 2]];
    yield 'indexed array notation' => ['region[0]=1&region[1]=2', [1, 2]];
    yield 'mixed notation' => ['region=1&region[]=2', [1, 2]];
    yield 'empty value' => ['region=1&region=', [1]];
    yield 'empty filters' => ['region=&city=&organiser=', [1, 2, 3]];
    yield 'nested value ignored' => ['region=1&region[x][y]=2', [1]];
    yield 'encoded value' => ['%72egion=%31&region=%32', [1, 2]];
    yield 'encoded separator stays in value' => ['region=1%26region%3D2', []];
    yield 'unknown region' => ['region=999', []];
    yield 'repeated city' => ['city=11&city=12', [1, 2]];
    yield 'repeated organiser' => ['organiser=101&organiser=102', [1, 2]];
    yield 'organiser array' => ['organiser[]=101&organiser[]=102', [1, 2]];
    yield 'city or organiser' => ['city=11&organiser=102', [1, 2]];
    yield 'organiser or city' => ['organiser=102&city=11', [1, 2]];
    yield 'city or parent organiser' => ['city=13&organiser=102', [2, 3]];
    yield 'city without matching organiser' => ['city=11&organiser=999', [1]];
    yield 'organiser without matching city' => ['city=999&organiser=102', [2]];
    yield 'no matching city or organiser' => ['city=999&organiser=999', []];
    yield 'organiser without parent field' => ['organiser=101', [1], FALSE];
    yield 'city or organiser without parent field' => ['city=11&organiser=103', [1, 3], FALSE];
    yield 'city survives unknown organiser without parent field' => ['city=11&organiser=999', [1], FALSE];
    yield 'empty organiser results without parent field' => ['organiser=999', [], FALSE];
    yield 'different filters retain OR' => ['region=1&region=2&city=13', [1, 2, 3]];
    yield 'interleaved filters' => ['region=1&city=13&region=2&city=12', [1, 2, 3]];
  }

  /**
   * Tests exporting several organisers in the feed and single-event download.
   */
  public function testOrganiserProperties(): void {
    $event = $this->eventNode(1, [
      $this->organisation('Espoon Vihreät ry', '030'),
      $this->organisation('Nimi, ry', '29'),
      $this->organisation('Järjestäjä ilman tunnistetta', ''),
      $this->organisation('Julkaisematon yhdistys', '99', FALSE),
    ]);

    $query = $this->createMock(QueryInterface::class);
    $query->method('condition')->willReturnSelf();
    $query->method('accessCheck')->willReturnSelf();
    $query->method('addMetaData')->willReturnSelf();
    $query->method('execute')->willReturn([1]);
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('getQuery')->willReturn($query);
    $storage->method('loadMultiple')->willReturn([$event]);
    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $entity_type_manager->method('getStorage')->willReturn($storage);
    $controller = new IcalController($entity_type_manager, $this->createMock(EntityFieldManagerInterface::class));

    $feed = $controller->getIcal(Request::create('/events.ics', server: ['HTTP_ORIGIN' => 'https://example.net']));
    $download = $controller->getEventIcal($event);
    self::assertSame('*', $feed->headers->get('Access-Control-Allow-Origin'));
    self::assertFalse($download->headers->has('Access-Control-Allow-Origin'));
    foreach ([$feed, $download] as $response) {
      preg_match_all('/^X-ORGANISER[;:].*\r$/m', $response->getContent(), $lines);
      self::assertSame([
        "X-ORGANISER;X-ORGANISER-ID=030:Espoon Vihreät ry\r",
        "X-ORGANISER;X-ORGANISER-ID=29:Nimi\\, ry\r",
        "X-ORGANISER:Järjestäjä ilman tunnistetta\r",
      ], $lines[0]);
    }
  }

  /**
   * Evaluates the query conditions against a fixture row.
   */
  private function matchesRow(ConditionInterface $group, array $row, bool $parent_field_exists = TRUE): bool {
    $matches = [];
    foreach ($group->conditions() as $condition) {
      $field = $condition['field'];
      // Drupal cannot compile a reference path through an uninstalled field.
      if (!$parent_field_exists && is_string($field) && str_contains($field, 'field_parent_organisation')) {
        throw new QueryException('field_parent_organisation not found');
      }
      $matches[] = $field instanceof ConditionInterface
        ? $this->matchesRow($field, $row, $parent_field_exists)
        : in_array($row[$field] ?? NULL, (array) $condition['value']);
    }
    return $group->getConjunction() === 'OR' ? in_array(TRUE, $matches, TRUE) : !in_array(FALSE, $matches, TRUE);
  }

  /**
   * Creates a minimal event that can be exported by the real iCal library.
   */
  private function eventNode(int $id, array $organisers = []): NodeInterface {
    $empty_field = $this->createMock(FieldItemListInterface::class);
    $empty_field->method('getValue')->willReturn([]);
    $uuid = $this->createMock(FieldItemListInterface::class);
    $uuid->method('getString')->willReturn('event-' . $id);
    $fields = [
      'uuid' => $uuid,
      'field_description' => $empty_field,
      'field_event_datetime' => $empty_field,
      'field_event_type' => (object) ['entity' => NULL],
      'field_place' => (object) ['entity' => NULL],
    ];
    $url = $this->createMock(Url::class);
    $url->method('toString')->willReturn('https://example.com/event/' . $id);
    $node = $this->createMock(Node::class);
    $node->method('id')->willReturn($id);
    $node->method('getType')->willReturn('event');
    $node->method('isPublished')->willReturn(TRUE);
    $node->method('access')->with('view', self::isInstanceOf(AnonymousUserSession::class))
      ->willReturn($id !== 5);
    $node->method('getTitle')->willReturn('Event ' . $id);
    $node->method('toUrl')->willReturn($url);
    $node->method('__get')->willReturnCallback(fn ($name) => $fields[$name]);
    if ($organisers) {
      $field = $this->createMock(EntityReferenceFieldItemListInterface::class);
      $field->method('referencedEntities')->willReturn($organisers);
      $node->method('hasField')->with('field_event_organiser')->willReturn(TRUE);
      $node->method('get')->with('field_event_organiser')->willReturn($field);
    }
    return $node;
  }

  /**
   * Creates an organisation with an optional official ID.
   */
  private function organisation(string $name, string $official_id, bool $published = TRUE): NodeInterface {
    $organiser = $this->createMock(NodeInterface::class);
    $organiser->method('bundle')->willReturn('organisation');
    $organiser->method('getTitle')->willReturn($name);
    $organiser->method('isPublished')->willReturn($published);
    $organiser->method('access')->with('view', self::isInstanceOf(AnonymousUserSession::class))
      ->willReturn(TRUE);
    $organiser->method('hasField')->with('field_official_id')->willReturn(TRUE);
    $field = $this->createMock(FieldItemListInterface::class);
    $field->method('getString')->willReturn($official_id);
    $organiser->method('get')->with('field_official_id')->willReturn($field);
    return $organiser;
  }

}
