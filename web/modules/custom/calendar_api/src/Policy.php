<?php

declare(strict_types=1);

namespace Drupal\calendar_api;

use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/** Pure wire validation and registration policy, shared by API and forms. */
final class Policy {
  public static function uuid(string $id): string {
    if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $id)) {
      throw new BadRequestHttpException('Invalid operation UUID.');
    }
    return strtolower($id);
  }

  public static function payload(mixed $value): array {
    if (!is_array($value) || count($value) !== 5) {
      throw new BadRequestHttpException('Expected five participation fields.');
    }
    foreach (['event_id', 'candidate_id', 'district', 'campaign'] as $key) {
      if (!isset($value[$key]) || !is_string($value[$key]) || $value[$key] === '' || strlen($value[$key]) > 100) {
        throw new BadRequestHttpException('Invalid ' . $key);
      }
    }
    if (!isset($value['registered']) || !is_bool($value['registered'])) {
      throw new BadRequestHttpException('registered must be a JSON boolean.');
    }
    // Fixed order makes retries independent of JSON object key ordering.
    return array_intersect_key(array_replace(array_fill_keys(['event_id', 'candidate_id', 'registered', 'district', 'campaign'], NULL), $value), array_flip(['event_id', 'candidate_id', 'registered', 'district', 'campaign']));
  }

  public static function open(bool $public, bool $cancelled, bool $enabled, int $start, ?int $deadline, int $capacity, int $count, int $now): bool {
    return $public && !$cancelled && $enabled && $now < $start && ($deadline === NULL || $now < $deadline) && ($capacity === 0 || $count < $capacity);
  }
}
