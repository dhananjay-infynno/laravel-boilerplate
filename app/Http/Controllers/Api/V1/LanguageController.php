<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\Language;
use App\Traits\ApiResponser;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;

/**
 * The languages a customer can pick, before they have signed in.
 *
 * The sign-in, sign-up and forgot-password screens offer a language switch, and
 * they run before there is a settings payload to read `available_languages`
 * from. This is that list, and nothing else — the same rows, from the same
 * `Support\Language::forClient()`, so the two can never disagree.
 *
 * Replaces the boilerplate's `config/language.php` + `lang/*.json` endpoint,
 * which listed English only and served translation files that did not exist.
 */
#[Group('Languages', weight: 20)]
final class LanguageController extends Controller
{
    use ApiResponser;

    /**
     * Languages on offer.
     *
     * @unauthenticated
     *
     * @response array{data: array<int, array{code: string, name: string, native: string, enabled: bool}>}
     */
    public function index(): JsonResponse
    {
        return $this->success(Language::forClient());
    }
}
