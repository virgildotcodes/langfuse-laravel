<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Prism;

use Generator;
use Illuminate\Container\Container;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use Prism\Prism\Audio\AudioResponse as TextToSpeechResponse;
use Prism\Prism\Audio\SpeechToTextRequest;
use Prism\Prism\Audio\TextResponse as SpeechToTextResponse;
use Prism\Prism\Audio\TextToSpeechRequest;
use Prism\Prism\Embeddings\Request as EmbeddingsRequest;
use Prism\Prism\Embeddings\Response as EmbeddingsResponse;
use Prism\Prism\Images\Request as ImagesRequest;
use Prism\Prism\Images\Response as ImagesResponse;
use Prism\Prism\Moderation\Request as ModerationRequest;
use Prism\Prism\Moderation\Response as ModerationResponse;
use Prism\Prism\Providers\Provider;
use Prism\Prism\Structured\Request as StructuredRequest;
use Prism\Prism\Structured\Response as StructuredResponse;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\Text\Response as TextResponse;
use Throwable;
use VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface;
use VirgilDotCodes\Langfuse\Dto\GenerationBody;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\Objects\LangfuseTrace;
use VirgilDotCodes\Langfuse\Objects\NullLangfuseTrace;
use VirgilDotCodes\Langfuse\Prompt\CurrentPromptRegistry;

/**
 * Traces Prism's text(), structured() and stream() calls as generations opened
 * when the call starts and active while the provider runs, so spans started
 * inside - by the provider's HTTP client, a tool, the application - nest
 * under them.
 *
 * Without explicit overrides, the Langfuse client and prompt registry are
 * resolved from the active container when each Prism operation is called, so a
 * provider resolved once keeps recording on the current scope's client after
 * Octane or a queue worker resets scoped instances, and a stream records on
 * the client of the scope it was created in.
 */
class TracingProvider extends Provider
{
    public function __construct(
        private readonly Provider $inner,
        private readonly ?LangfuseClientInterface $langfuse = null,
        private readonly ?CurrentPromptRegistry $prompts = null,
    ) {}

    public function text(TextRequest $request): TextResponse
    {
        $generation = $this->open($request);

        if ($generation === null) {
            return $this->inner->text($request);
        }

        $response = $generation->run(fn(): TextResponse => $this->inner->text($request));
        $generation->succeed($response->text, $response->usage, $response->finishReason->name);

        return $response;
    }

    public function structured(StructuredRequest $request): StructuredResponse
    {
        $generation = $this->open($request);

        if ($generation === null) {
            return $this->inner->structured($request);
        }

        $response = $generation->run(fn(): StructuredResponse => $this->inner->structured($request));
        $generation->succeed($response->structured, $response->usage, $response->finishReason->name);

        return $response;
    }

    /**
     * The generation opens, on the client of the scope the stream is created
     * in, when this is called; the provider's stream starts on the first
     * iteration.
     *
     * @return Generator<\Prism\Prism\Streaming\Events\StreamEvent>
     */
    public function stream(TextRequest $request): Generator
    {
        $generation = $this->open($request);

        if ($generation === null) {
            return $this->inner->stream($request);
        }

        return $generation->stream(fn(): Generator => $this->inner->stream($request));
    }

    public function embeddings(EmbeddingsRequest $request): EmbeddingsResponse
    {
        return $this->inner->embeddings($request);
    }

    public function images(ImagesRequest $request): ImagesResponse
    {
        return $this->inner->images($request);
    }

    public function moderation(ModerationRequest $request): ModerationResponse
    {
        return $this->inner->moderation($request);
    }

    public function textToSpeech(TextToSpeechRequest $request): TextToSpeechResponse
    {
        return $this->inner->textToSpeech($request);
    }

    public function speechToText(SpeechToTextRequest $request): SpeechToTextResponse
    {
        return $this->inner->speechToText($request);
    }

    public function handleRequestException(string $model, RequestException $e): never
    {
        $this->inner->handleRequestException($model, $e);
    }

    /**
     * Opens the call's generation under the active observation - an outer
     * Prism call's generation, say - or else under the current trace, or under
     * a trace started for this call. Tracing never stops the call: when the
     * client or prompt registry cannot be resolved, or the generation cannot
     * be opened, a warning is logged and the call runs untraced.
     */
    private function open(TextRequest|StructuredRequest $request): ?PrismGeneration
    {
        try {
            $langfuse = $this->langfuse();
            $body = $this->buildGenerationBody($request)->withPrompt($this->prompts()->consume());
            $active = $langfuse->currentObservation();

            if ($active !== null) {
                return new PrismGeneration($langfuse, $langfuse->currentTrace(), false, $active->generation($body));
            }

            $owned = $langfuse->currentTrace() instanceof NullLangfuseTrace;
            $trace = $this->createTrace($langfuse, $request);

            return new PrismGeneration($langfuse, $trace, $owned, $trace->generation($body));
        } catch (Throwable $throwable) {
            Log::warning('Langfuse could not trace a Prism call; it runs untraced', [
                'model' => $request->model(),
                'exception' => $throwable->getMessage(),
            ]);

            return null;
        }
    }

    private function buildGenerationBody(TextRequest|StructuredRequest $request): GenerationBody
    {
        return new GenerationBody(
            name: $request->model(),
            model: $request->model(),
            input: $this->extractInput($request),
            modelParameters: $this->extractModelParameters($request),
        );
    }

    private function createTrace(LangfuseClientInterface $langfuse, TextRequest|StructuredRequest $request): LangfuseTrace
    {
        $existing = $langfuse->currentTrace();

        if (! $existing instanceof NullLangfuseTrace) {
            return $existing;
        }

        return $langfuse->trace(new TraceBody(
            name: 'prism-' . $request->model(),
            input: $this->extractInput($request),
            metadata: [
                'provider' => $request->provider(),
                'source' => 'prism-auto-instrumentation',
            ],
        ));
    }

    private function langfuse(): LangfuseClientInterface
    {
        return $this->langfuse ?? Container::getInstance()->make(LangfuseClientInterface::class);
    }

    private function prompts(): CurrentPromptRegistry
    {
        return $this->prompts ?? Container::getInstance()->make(CurrentPromptRegistry::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function extractInput(TextRequest|StructuredRequest $request): array
    {
        $input = [];

        $systemPrompts = $request->systemPrompts();
        if ($systemPrompts !== []) {
            $input['systemPrompts'] = array_map(
                fn($sp): string => $sp->content,
                $systemPrompts,
            );
        }

        if ($request->prompt() !== null) {
            $input['prompt'] = $request->prompt();
        }

        $messages = $request->messages();
        if ($messages !== []) {
            $input['messageCount'] = count($messages);
        }

        return $input;
    }

    /**
     * @return array<string, mixed>
     */
    private function extractModelParameters(TextRequest|StructuredRequest $request): array
    {
        return array_filter([
            'temperature' => $request->temperature(),
            'maxTokens' => $request->maxTokens(),
            'topP' => $request->topP(),
        ], fn(mixed $v): bool => $v !== null);
    }
}
