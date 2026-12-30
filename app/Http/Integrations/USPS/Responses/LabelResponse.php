<?php

namespace App\Http\Integrations\USPS\Responses;

use Saloon\Http\Response;

class LabelResponse extends Response
{
    public array $metadata = [];

    public string $label = '';

    /**
     * The reprint endpoints' third part — `{"reprintNumber": n, "reprintLimit": 3}`.
     * Empty on a label purchase, which has only the two parts.
     *
     * @var array<string, mixed>
     */
    public array $reprintInfo = [];

    /**
     * The log lines here never hold the reply itself: it can echo the
     * recipient's tax ID or the exporter's EIN, and only the adapter knows
     * those values. It logs a scrubbed copy of a purchase's reply
     * (`pii-retention/06`).
     */
    public function parseBody(): void
    {
        $contentType = $this->headers()->get('Content-Type') ?? '';

        // Check if this is a JSON error response
        if (str_contains($contentType, 'application/json')) {
            $json = $this->json();
            logger()->error('USPS Label Error Response', [
                'status' => $this->status(),
                'code' => $json['error']['code'] ?? null,
            ]);
            throw new \Exception('USPS Label Error: '.($json['error']['message'] ?? 'Unknown error'));
        }

        // Extract boundary from Content-Type header
        if (! preg_match('/boundary=([^\s;]+)/i', $contentType, $matches)) {
            throw new \Exception('Could not find boundary in Content-Type header');
        }

        $boundary = trim($matches[1], '"');
        $parts = $this->parseMultipart($this->body(), $boundary);

        // First part: JSON metadata. Read before the parts are counted, so a
        // reply missing its label part still says which label it was.
        $metadata = isset($parts[0]) ? json_decode($parts[0]['body'], true) : null;
        $this->metadata = is_array($metadata) ? $metadata : [];

        if (count($parts) < 2) {
            logger()->error('USPS Label Response: Expected at least 2 parts', [
                'parts_count' => count($parts),
                'status' => $this->status(),
                'body_length' => strlen($this->body()),
            ]);
            throw new \Exception('Invalid USPS label response format: expected at least 2 parts');
        }

        // Second part: Base64 encoded label
        $this->label = $parts[1]['body'];

        $reprintInfo = isset($parts[2]) ? json_decode($parts[2]['body'], true) : null;
        $this->reprintInfo = is_array($reprintInfo) ? $reprintInfo : [];

        logger()->debug('USPS Label Parsed', [
            'tracking_number' => $this->metadata['internationalTrackingNumber']
                ?? $this->metadata['trackingNumber']
                ?? 'N/A',
            'postage' => $this->metadata['postage'] ?? 'N/A',
            'label_length' => strlen($this->label),
        ]);
    }

    /**
     * Parse a multipart response body into its component parts.
     *
     * @return array<int, array{headers: string, body: string}>
     */
    private function parseMultipart(string $body, string $boundary): array
    {
        $parts = [];
        $segments = explode('--'.$boundary, $body);

        foreach ($segments as $segment) {
            $segment = trim($segment);

            // Skip empty segments and closing boundary marker
            if ($segment === '' || $segment === '--') {
                continue;
            }

            // Split headers from body at double newline
            $split = preg_split('/\r?\n\r?\n/', $segment, 2);

            if (count($split) === 2) {
                $parts[] = [
                    'headers' => $split[0],
                    'body' => trim($split[1]),
                ];
            }
        }

        return $parts;
    }
}
