<?php

declare(strict_types=1);

namespace App\Modules\Warnings\Application;

use App\Modules\Warnings\Infrastructure\Eloquent\WarningTemplate;
use App\Support\Database\ConcurrencyConflict;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * HR's ready-made violation texts (owner 2026-12-09, warnings س1 ب): add, edit, stop and restart. A warning copies the text when it
 * is written, so editing or stopping a template never changes a warning already given.
 */
final class WarningTemplates
{
    /** @return list<array<string, mixed>> every template, active first, then by title */
    public function all(): array
    {
        return array_values(WarningTemplate::orderByDesc('active')->orderBy('title')->get()->map(fn (WarningTemplate $w) => self::row($w))->all());
    }

    /**
     * @param  array{title: string, body: string}  $data
     * @return array<string, mixed>
     */
    public function add(array $data): array
    {
        $this->assertFreeTitle($data['title']);

        return self::row(WarningTemplate::create([...$data, 'active' => true, 'version' => 1]));
    }

    /**
     * @param  array{title?: string, body?: string, active?: bool}  $data
     * @return array<string, mixed>
     */
    public function change(string $id, int $version, array $data): array
    {
        return DB::transaction(function () use ($id, $version, $data): array {
            $template = WarningTemplate::lockForUpdate()->find($id) ?? throw new ModelNotFoundException;
            if ($template->version !== $version) {
                throw new ConcurrencyConflict;
            }
            if (isset($data['title'])) {
                $this->assertFreeTitle($data['title'], $id);
            }
            $template->fill([...$data, 'version' => $version + 1])->save();

            return self::row($template);
        });
    }

    private function assertFreeTitle(string $title, ?string $except = null): void
    {
        if (WarningTemplate::where('title', $title)->when($except, fn ($q) => $q->whereKeyNot($except))->exists()) {
            throw ValidationException::withMessages(['title' => __('warnings.template_title_taken')]);
        }
    }

    /** @return array<string, mixed> */
    private static function row(WarningTemplate $w): array
    {
        return ['id' => $w->id, 'title' => $w->title, 'body' => $w->body, 'active' => $w->active, 'version' => $w->version];
    }
}
