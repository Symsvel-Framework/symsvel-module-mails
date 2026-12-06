<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/** Common BO and App JSON contract; no identity or permission decisions. */
final class MailJsonRequest
{
    public static function writePayload(#[\SensitiveParameter] Request $request, array $fields): array|JsonResponse
    {
        $payload = self::payload($request, [...$fields, 'revision']);
        if ($payload instanceof JsonResponse) {
            return $payload;
        }
        if ($payload['revision'] !== null && !preg_match('/^[a-f0-9]{32}$/D', $payload['revision'])) {
            return self::failure(400, 'invalid_request');
        }

        return $payload;
    }

    public static function payload(#[\SensitiveParameter] Request $request, array $fields): array|JsonResponse
    {
        $media = strtolower(trim(explode(';', $request->headers->get('Content-Type', ''))[0]));
        if ($media !== 'application/json') {
            return self::failure(415, 'unsupported_media_type');
        }
        $raw = $request->getContent();
        if (strlen($raw) > 524288) {
            return self::failure(400, 'invalid_request');
        }
        try {
            $decoded = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return self::failure(400, 'invalid_request');
        }
        if (!is_array($decoded) || array_is_list($decoded) || count($decoded) !== count($fields)
            || array_diff(array_keys($decoded), $fields) !== []) {
            return self::failure(400, 'invalid_request');
        }
        foreach ($decoded as $value) {
            if ($value !== null && (!is_string($value) || strlen($value) > 65536)) {
                return self::failure(400, 'invalid_request');
            }
        }

        return $decoded;
    }

    public static function failure(int $status, string $code): JsonResponse
    {
        return self::reply(['error' => ['code' => $code]], $status);
    }

    public static function reply(array $payload, int $status = 200): JsonResponse
    {
        $response = new JsonResponse($payload, $status);
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('Pragma', 'no-cache');
        return $response;
    }
}
