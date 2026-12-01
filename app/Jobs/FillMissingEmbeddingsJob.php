<?php

namespace App\Jobs;

use App\Models\Document;
use App\Services\DocumentIngestionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Complète en arrière-plan les embeddings restés vides d'un document (Gemini injoignable ou quota
 * dépassé pendant l'indexation). Classe dédiée et non fonction anonyme : le worker éphémère coupe
 * une tâche sans $timeout au bout de 60 s, trop court pour attendre la fin d'un quota Gemini.
 */
class FillMissingEmbeddingsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public readonly Document $document)
    {
    }

    public function handle(DocumentIngestionService $ingestionService): void
    {
        $ingestionService->fillMissingEmbeddings($this->document);
    }
}
