<?php
declare(strict_types=1);

namespace App;

use App\AI\AiValidatorService;
use App\AI\OllamaClient;
use App\AI\PromptLoader;
use App\Contracts\DraftParserInterface;
use App\Injector\InjectorT42;
use App\Parser\DocxT41Parser;
use App\Parser\FriendParserAdapter;
use App\Parser\PuebiFormatter;
use App\Parser\RuleBasedDraftBuilder;
use App\Storage\FeedbackRepository;

/**
 * Container pabrik layanan (Dependency Injection ringan tanpa framework)
 * agar endpoint API dan halaman view mudah disisipkan ke web PHP mana saja.
 */
final class AppContainer
{
    /** @var array<string, mixed> */
    private array $config;

    public function __construct(?array $overrideConfig = null)
    {
        $this->config = $overrideConfig ?? require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'app.php';
    }

    /**
     * @return array<string, mixed>
     */
    public function config(): array
    {
        return $this->config;
    }

    public function feedbackRepository(): FeedbackRepository
    {
        return new FeedbackRepository(
            (string) $this->config['paths']['history_file'],
            (int) $this->config['few_shot']['max_stored']
        );
    }

    public function promptLoader(): PromptLoader
    {
        return new PromptLoader(
            (string) $this->config['paths']['system_prompt_file'],
            (string) $this->config['paths']['feedback_prompt_file'],
            (int) $this->config['few_shot']['max_learned_rules']
        );
    }

    public function ollamaClient(): OllamaClient
    {
        $o = $this->config['ollama'];
        return new OllamaClient(
            (string) $o['base_url'],
            (string) $o['model'],
            (float) $o['temperature'],
            (int) $o['timeout_seconds'],
            (int) $o['num_ctx']
        );
    }

    public function puebiFormatter(): PuebiFormatter
    {
        $dictPath = isset($this->config['paths']['puebi_dictionary_file'])
            ? (string) $this->config['paths']['puebi_dictionary_file']
            : null;
        return new PuebiFormatter($dictPath);
    }

    public function draftParser(): DraftParserInterface
    {
        return new FriendParserAdapter(
            new DocxT41Parser(),
            new RuleBasedDraftBuilder($this->puebiFormatter())
        );
    }

    public function aiValidator(): AiValidatorService
    {
        return new AiValidatorService(
            $this->promptLoader(),
            $this->ollamaClient(),
            $this->feedbackRepository(),
            (int) $this->config['few_shot']['active_limit'],
            $this->puebiFormatter()
        );
    }

    public function injector(): InjectorT42
    {
        return new InjectorT42();
    }
}
