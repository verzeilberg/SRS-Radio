<?php

namespace App\Service;

use Symfony\Contracts\HttpClient\HttpClientInterface;

class TeamsNotificationService
{
    public function __construct(
        private HttpClientInterface $httpClient,
        private string $webhookUrl,
    ) {}

    public function sendMessage(string $message, string $title = 'SRS Radio'): bool
    {
        $isPowerAutomate = str_contains($this->webhookUrl, 'powerautomate') || str_contains($this->webhookUrl, 'powerplatform');

        if ($isPowerAutomate) {
            // The Teams Workflows webhook ("Post card in a chat or channel") only accepts an
            // Adaptive Card in attachments; plain fields are acknowledged with 202 but the flow
            // then fails, so nothing shows up in Teams.
            $payload = [
                'type' => 'message',
                'attachments' => [
                    [
                        'contentType' => 'application/vnd.microsoft.card.adaptive',
                        'contentUrl' => null,
                        'content' => [
                            '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
                            'type' => 'AdaptiveCard',
                            'version' => '1.4',
                            'body' => [
                                [
                                    'type' => 'TextBlock',
                                    'text' => $title,
                                    'size' => 'Medium',
                                    'weight' => 'Bolder',
                                    'wrap' => true,
                                ],
                                [
                                    'type' => 'TextBlock',
                                    'text' => $message,
                                    'wrap' => true,
                                ],
                            ],
                            'msteams' => ['width' => 'Full'],
                        ],
                    ],
                ],
            ];
        } else {
            $payload = [
                '@type' => 'MessageCard',
                '@context' => 'http://schema.org/extensions',
                'themeColor' => '0076D7',
                'summary' => $title,
                'sections' => [
                    [
                        'activityTitle' => $title,
                        'activitySubtitle' => (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Amsterdam')))->format('l, F j, Y'),
                        'text' => $message,
                        'markdown' => true,
                    ],
                ],
            ];
        }

        try {
            $response = $this->httpClient->request('POST', $this->webhookUrl, [
                'json' => $payload,
                'headers' => [
                    'Content-Type' => 'application/json',
                ],
            ]);

            return $response->getStatusCode() === 200 || $response->getStatusCode() === 202;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function sendAdaptiveCard(array $card): bool
    {
        $payload = [
            'type' => 'message',
            'attachments' => [
                [
                    'contentType' => 'application/vnd.microsoft.card.adaptive',
                    'content' => $card,
                ],
            ],
        ];

        try {
            $response = $this->httpClient->request('POST', $this->webhookUrl, [
                'json' => $payload,
                'headers' => [
                    'Content-Type' => 'application/json',
                ],
            ]);

            return $response->getStatusCode() === 200;
        } catch (\Throwable $e) {
            return false;
        }
    }
}