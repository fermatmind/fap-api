<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\V0_5\Cms;

use App\Http\Controllers\Controller;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\File;

final class EncyclopediaEditionController extends Controller
{
    public function __invoke(string $family, string $locale, string $edition): Response
    {
        abort_unless(in_array($family, ['iq', 'eq', 'disc', 'riasec', 'jung'], true), 404);
        $root = base_path('content_assets/'.$family.'_public/atlas');
        $manifest = File::json($root.'/manifest.json', JSON_THROW_ON_ERROR);
        $key = $locale.'/'.$edition;
        $entry = $manifest[$key] ?? null;
        abort_if($entry === null, 404);

        // Serve only the exact reviewed edition, never a different locale on a cache miss.
        $body = File::get($root.'/'.$key.'.json');
        abort_unless(hash_equals($entry['sha256'], hash('sha256', $body)), 503);

        return response($body, 200, [
            'Content-Type' => 'application/json; charset=utf-8',
            'Content-Language' => $locale === 'zh' ? 'zh-CN' : $locale,
            'X-Fermat-Content-SHA256' => $entry['sha256'],
        ]);
    }
}
