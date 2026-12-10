<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Cms\DelegatedBlogReview;
use Illuminate\Console\Command;
use Throwable;

/** @review-surface article */
final class ArticleApproveDelegatedBlogBatch extends Command
{
    protected $signature = 'articles:approve-delegated-blog-batch
        {--packet= : Exact review packet JSON file}
        {--signature= : File containing the delegate signature in base64}
        {--operator-evidence= : Independent review artifact supplied by the CMS operator}
        {--apply : Bind formal review to the exact drafts}';

    protected $description = 'Preflight or bind a delegated editorial approval for exact public-blog working revisions.';

    public function handle(DelegatedBlogReview $review): int
    {
        try {
            $payload = $this->readInput('packet', 65536);
            $signature = $this->readInput('signature', 128);
            $operatorEvidence = $this->option('operator-evidence') !== null
                ? $this->readInput('operator-evidence', 32768)
                : null;
            $result = $review->run($payload, $signature, (bool) $this->option('apply'), $operatorEvidence);
            $this->line(json_encode(['ok' => true, 'results' => $result], JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (Throwable $exception) {
            report($exception);
            $message = $exception instanceof \DomainException ? $exception->getMessage() : 'delegated_blog_review_failed';
            $this->line(json_encode(['ok' => false, 'error' => $message], JSON_THROW_ON_ERROR));

            return self::FAILURE;
        }
    }

    private function readInput(string $option, int $limit): string
    {
        $path = (string) $this->option($option);
        $source = $path !== '' && is_file($path) ? file_get_contents($path, length: $limit + 1) : false;
        if (! is_string($source) || $source === '' || strlen($source) > $limit) {
            throw new \DomainException('delegated_blog_review_input_unreadable');
        }

        return $source;
    }
}
