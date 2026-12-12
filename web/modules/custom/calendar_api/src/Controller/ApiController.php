<?php

declare(strict_types=1);

namespace Drupal\calendar_api\Controller;

use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\calendar_api\Api;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class ApiController implements ContainerInjectionInterface {
  public function __construct(private readonly Api $api) {}

  public static function create(ContainerInterface $container): self {
    return new self($container->get('calendar_api.api'));
  }

  public function events(Request $request): JsonResponse {
    $this->api->requireDiscovery();
    [$district, $campaign] = $this->scope($request);
    return $this->response(['events' => $this->api->events($district, $campaign)]);
  }

  public function event(Request $request, string $id): JsonResponse {
    $this->api->requireDiscovery();
    [$district, $campaign] = $this->scope($request);
    return $this->response(['event' => $this->api->event($id, $district, $campaign)]);
  }

  public function putOperation(Request $request, string $uuid): JsonResponse {
    $credential = $this->api->authenticate($request);
    try {
      $payload = json_decode($request->getContent(), TRUE, 16, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException) {
      throw new BadRequestHttpException('Invalid JSON.');
    }
    $result = $this->api->put($uuid, $payload, $credential);
    return $this->response($result, $result['state'] === 'pending' ? 202 : 200);
  }

  public function operation(Request $request, string $uuid): JsonResponse {
    $credential = $this->api->authenticate($request);
    $result = $this->api->operation($uuid, $credential);
    return $this->response($result, $result['state'] === 'pending' ? 202 : 200);
  }

  private function scope(Request $request): array {
    $district = $request->query->get('district');
    $campaign = $request->query->get('campaign');
    if (!is_string($district) || $district === '' || !is_string($campaign) || $campaign === '' || strlen($campaign) > 100 || strlen($district) > 100) {
      throw new BadRequestHttpException('district and campaign are required (at most 100 characters each).');
    }
    return [$district, $campaign];
  }

  private function response(array $data, int $status = 200): JsonResponse {
    return new JsonResponse($data, $status, ['Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']);
  }
}
