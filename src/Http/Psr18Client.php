<?php
declare(strict_types=1);

namespace WPDev\SepGateway\Http;

use JsonException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface as Psr18ClientInterface;
use Psr\Http\Client\RequestExceptionInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use WPDev\SepGateway\Exception\SepException;
use Throwable;

/**
 * Bridges a PSR-18 HTTP client (+ PSR-17 factories) into WPDev\SepGateway\Http\ClientInterface.
 *
 * Host injects any PSR-18 stack, for example:
 * - Outside WordPress: GuzzleHttp\Client + Nyholm\Psr7\Factory\Psr17Factory
 * - Inside WordPress: a PSR-18 adapter over wp_remote_request() + any PSR-7/17 impl
 *
 * Timeout / TLS:
 * PSR-18 has no standard per-request options bag, and PSR-7 RequestInterface has no
 * attributes (only ServerRequest does). Configure defaults on the injected client
 * (Guzzle constructor, WP adapter options), and/or pass $configureRequest to apply
 * host-specific per-request options from Config's timeout / verifySsl values.
 *
 * Example (Guzzle-style request option bag via middleware is host-specific):
 *
 *   new Psr18Client($guzzle, $psr17, $psr17, function ($request, $timeout, $verify) {
 *       // e.g. stash options for a host middleware, or return $request unchanged
 *       return $request;
 *   });
 */
final class Psr18Client implements ClientInterface
{
    private Psr18ClientInterface $client;
    private RequestFactoryInterface $requestFactory;
    private StreamFactoryInterface $streamFactory;

    /** @var callable|null */
    private $configureRequest;

    /**
     * @param callable(RequestInterface $request, int $timeoutSeconds, bool $verifySsl): RequestInterface|null $configureRequest
     */
    public function __construct(
        Psr18ClientInterface $client,
        RequestFactoryInterface $requestFactory,
        StreamFactoryInterface $streamFactory,
        $configureRequest = null
    ) {
        if ($configureRequest !== null && ! is_callable($configureRequest)) {
            throw new SepException(
                'configureRequest must be callable or null.',
                'sep_invalid_psr18_config'
            );
        }
        $this->client = $client;
        $this->requestFactory = $requestFactory;
        $this->streamFactory = $streamFactory;
        $this->configureRequest = $configureRequest;
    }

    public function postJson(
        string $url,
        $body,
        array $headers = [],
        int $timeoutSeconds = 45,
        bool $verifySsl = true
    ): Response {
        try {
            $payload = is_string($body)
                ? $body
                : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new SepException(
                'Unable to encode SEP request body as JSON.',
                'sep_json_encode',
                0,
                $e
            );
        }

        $request = $this->requestFactory
            ->createRequest('POST', $url)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Accept', 'application/json')
            ->withBody($this->streamFactory->createStream($payload));

        foreach ($headers as $name => $value) {
            $request = $request->withHeader((string) $name, (string) $value);
        }

        if ($this->configureRequest !== null) {
            /** @var callable $configure */
            $configure = $this->configureRequest;
            $request = $configure($request, $timeoutSeconds, $verifySsl);
            if (! $request instanceof RequestInterface) {
                throw new SepException(
                    'configureRequest must return a PSR-7 RequestInterface.',
                    'sep_invalid_psr18_config'
                );
            }
        }

        try {
            $psrResponse = $this->client->sendRequest($request);
        } catch (RequestExceptionInterface $e) {
            // The request itself is malformed: a retry would fail identically.
            throw new SepException(
                'SEP HTTP request rejected: ' . $e->getMessage(),
                'sep_http_request_invalid',
                0,
                $e
            );
        } catch (ClientExceptionInterface $e) {
            // Covers NetworkExceptionInterface too (it extends ClientExceptionInterface).
            throw new SepException(
                'SEP HTTP request failed: ' . $e->getMessage(),
                $this->isTimeoutMessage($e->getMessage()) ? 'sep_http_timeout' : 'sep_http_failed',
                0,
                $e
            );
        } catch (SepException $e) {
            throw $e;
        } catch (Throwable $e) {
            // Injected clients are third-party code; a non-PSR exception must never
            // escape past ClientInterface, or Client/Gateway error handling is bypassed.
            throw new SepException(
                'SEP HTTP request failed: ' . $e->getMessage(),
                'sep_http_failed',
                0,
                $e
            );
        }

        $stream = $psrResponse->getBody();
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
        $rawBody = $stream->getContents();
        $json = json_decode($rawBody, true);

        $parsedHeaders = [];
        foreach ($psrResponse->getHeaders() as $name => $values) {
            $parsedHeaders[(string) $name] = implode(', ', $values);
        }

        return new Response(
            $psrResponse->getStatusCode(),
            $rawBody,
            $parsedHeaders,
            is_array($json) ? $json : null
        );
    }

    private function isTimeoutMessage(string $message): bool
    {
        $message = strtolower($message);

        return strpos($message, 'timed out') !== false
            || strpos($message, 'timeout') !== false
            || strpos($message, 'operation timed out') !== false
            || strpos($message, 'curl error 28') !== false;
    }
}
