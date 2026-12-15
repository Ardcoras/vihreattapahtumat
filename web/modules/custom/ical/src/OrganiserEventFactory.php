<?php

declare(strict_types=1);

namespace Drupal\ical;

use Drupal\Core\Session\AnonymousUserSession;
use Drupal\node\NodeInterface;
use Eluceo\iCal\Domain\Entity\Event;
use Eluceo\iCal\Presentation\Component\Property;
use Eluceo\iCal\Presentation\Component\Property\Parameter;
use Eluceo\iCal\Presentation\Component\Property\Value\TextValue;
use Eluceo\iCal\Presentation\Factory\EventFactory;
use Generator;

/**
 * Adds public organiser names and official IDs to iCalendar events.
 */
final class OrganiserEventFactory extends EventFactory {

  private readonly AnonymousUserSession $publicAccount;

  /**
   * @param \Drupal\node\NodeInterface[] $nodesByUid
   *   The source event nodes keyed by their iCalendar UID.
   */
  public function __construct(private readonly array $nodesByUid) {
    parent::__construct();
    $this->publicAccount = new AnonymousUserSession();
  }

  /**
   * {@inheritdoc}
   */
  protected function getProperties(Event $event): Generator {
    yield from parent::getProperties($event);

    $node = $this->nodesByUid[(string) $event->getUniqueIdentifier()] ?? NULL;
    if (!$node?->hasField('field_event_organiser')) {
      return;
    }

    foreach ($node->get('field_event_organiser')->referencedEntities() as $organiser) {
      if (!$organiser instanceof NodeInterface || $organiser->bundle() !== 'organisation' ||
          !$organiser->isPublished() || !$organiser->access('view', $this->publicAccount)) {
        continue;
      }

      $official_id = $organiser->hasField('field_official_id')
        ? $organiser->get('field_official_id')->getString()
        : '';
      $parameters = ctype_digit($official_id)
        ? [new Parameter('X-ORGANISER-ID', new TextValue($official_id))]
        : [];
      yield new Property('X-ORGANISER', new TextValue($organiser->getTitle()), $parameters);
    }
  }

}
