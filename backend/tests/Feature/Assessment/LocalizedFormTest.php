<?php

declare(strict_types=1);

namespace Tests\Feature\Assessment;

use App\Exceptions\Api\ApiProblemException;
use App\Models\Attempt;
use App\Models\User;
use App\Services\Assessment\DiscLikertScorer;
use App\Services\Assessment\LocalizedForm;
use App\Services\Assessment\Scorers\CareerAssessmentScorer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

final class LocalizedFormTest extends TestCase
{
    use RefreshDatabase;

    public function test_added_languages_require_a_matching_published_binding(): void
    {
        foreach (['ar', 'fa', 'ur', 'hi', 'bn', 'mr', 'ta', 'ru', 'vi', 'th', 'tl'] as $locale) {
            $form = 'DISC60';
            $key = "content_packs.assessment_releases.DISC_BEHAVIOR.$locale.$form";
            config([$key => ['current' => 'R1', 'versions' => ['R1' => ['locale' => $locale, 'form' => $form, 'questions' => 'q1',
                'scoring' => DiscLikertScorer::SCORING, 'result' => 'f1', 'newAttempt' => true, 'oldRead' => true]]]]);
            $pin = LocalizedForm::pin('DISC_BEHAVIOR', $locale, $form, 'R1');
            $this->assertSame($locale, $pin['locale']);
            config([$key.'.versions.R1.newAttempt' => false]);
            try {
                LocalizedForm::pin('DISC_BEHAVIOR', $locale, $form, 'R1');
                $this->fail('Withdrawn edition started');
            } catch (ApiProblemException $error) {
                $this->assertSame(409, $error->getStatusCode());
            }
            ksort($pin);
            $this->assertSame($pin, LocalizedForm::pin('DISC_BEHAVIOR', $locale, $form, 'R1', $pin));
        }
    }

    private function owner(): string
    {
        $token = 'fm_'.Str::uuid();
        DB::table('auth_tokens')->insert([
            'anon_id' => (string) Str::uuid(), 'token_hash' => hash('sha256', $token), 'user_id' => User::factory()->create()->getKey(),
            'org_id' => 0, 'role' => 'public', 'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $token;
    }

    private function publish(string $scale, string $form, string $scoring): string
    {
        $key = "content_packs.assessment_releases.$scale.es.$form";
        config([$key => ['current' => 'R1', 'versions' => ['R1' => ['locale' => 'es', 'form' => $form, 'questions' => 'q1',
            'scoring' => $scoring, 'result' => 'f1', 'newAttempt' => true, 'oldRead' => true]]]]);

        return $key;
    }

    public function test_career_free_only_release_and_authorized_read(): void
    {
        $url = '/api/v0.5/career-assessment';
        $form = app(CareerAssessmentScorer::class)->questionnaire();
        $answers = [];
        foreach ($form['items'] as $item) {
            $answers[$item['id']] = $item['section'] === 'context' ? null : ($item['axis'] === 'I' ? 5 : 3);
        }
        $id = (string) Str::uuid();
        $payload = ['locale' => 'es', 'release' => 'R1', 'form_version' => $form['form_version'], 'answers' => $answers,
            'market' => 'INTERNATIONAL', 'submission_id' => $id, 'include_report' => true];
        $this->postJson($url.'/score', $payload)->assertStatus(409);
        $key = $this->publish('CAREER94', $form['form_version'], CareerAssessmentScorer::MODEL_VERSION);
        $this->postJson($url.'/score', $payload)->assertOk()->assertJsonPath('axes.interest.I.score', 100)
            ->assertJsonMissingPath('purchase_offers')->assertJsonMissingPath('axes.style');
        $owner = $this->owner();
        $this->withToken($owner)->postJson($url.'/results', $payload)->assertOk()->assertJsonPath('result_revision', 'f1')
            ->assertJsonMissingPath('offers')->assertJsonMissingPath('premium');
        $resume = ['submission_id' => (string) Str::uuid()] + $payload;
        $draft = ['draft_only' => true] + $resume;
        unset($draft['answers']);
        $this->withToken($owner)->postJson($url.'/results', $draft)->assertOk()->assertJsonPath('release', 'R1');
        config([$key.'.current' => 'R2', $key.'.versions.R1.newAttempt' => false]);
        $this->withToken($owner)->postJson($url.'/results', $draft)->assertOk();
        $this->withToken($owner)->postJson($url.'/results', ['submission_id' => (string) Str::uuid()] + $draft)->assertStatus(409);
        config([$key.'.versions.R1.oldRead' => false]);
        $this->withToken($owner)->postJson($url.'/results', $resume)->assertStatus(409);
        config([$key.'.versions.R1.oldRead' => true]);
        $this->withToken($owner)->postJson($url.'/results', $resume)->assertOk();

        $this->withToken($owner)->postJson($url.'/results', $payload)->assertOk()->assertJsonPath('attempt_id', $id);
        $this->withToken($owner)->postJson($url.'/results', ['submission_id' => (string) Str::uuid()] + $payload)->assertStatus(409);
        $path = $url.'/results/'.$id;
        $this->withToken($owner)->getJson($path)->assertOk()->assertJsonPath('locale', 'es');
        $this->withToken($owner)->getJson($path.'?locale=en')->assertStatus(409);
        $this->withToken($this->owner())->getJson($path)->assertNotFound();
        config([$key.'.versions.R1.result' => 'other']);
        $this->withToken($owner)->getJson($path)->assertStatus(409);
    }

    public function test_disc_original_scores_and_retries(): void
    {
        config(['payments.career94.enabled' => true]);
        config(['payments.career94.enabled' => false]);
        $url = '/api/v0.3/disc-assessment/results';
        $answers = [];
        foreach ((new DiscLikertScorer)->questions() as $item) {
            $value = ['D' => 4, 'I' => 3, 'S' => 2, 'C' => 3][$item['direction']];
            $answers[$item['id']] = (string) ($item['reverse'] ? 6 - $value : $value);
        }
        $this->withToken($this->owner());
        $payload = ['locale' => 'es', 'release' => 'R1', 'form_code' => DiscLikertScorer::FORM, 'form_version' => DiscLikertScorer::VERSION,
            'answers' => $answers, 'client_ref' => (string) Str::uuid()];
        $this->postJson($url, $payload)->assertStatus(409);
        $key = $this->publish('DISC_BEHAVIOR', DiscLikertScorer::FORM, DiscLikertScorer::SCORING);
        $response = $this->postJson($url, $payload)->assertOk()->assertJsonPath('result.disc.raw_sums.D', 60)
            ->assertJsonPath('result.disc.scores_100.S', 25)->assertJsonMissingPath('report_purchase');
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('attempt_id', $response->json('attempt_id'));
        $attempt = Attempt::withoutGlobalScopes()->findOrFail($response->json('attempt_id'));
        $resume = ['client_ref' => (string) Str::uuid()] + $payload;
        $draft = ['draft_only' => true] + $resume;
        unset($draft['answers']);
        $this->postJson($url, $draft)->assertOk()->assertJsonPath('release', 'R1');
        config([$key.'.current' => 'R2', $key.'.versions.R1.newAttempt' => false]);
        $this->postJson($url, $draft)->assertOk();
        $this->postJson($url, ['client_ref' => (string) Str::uuid()] + $draft)->assertStatus(409);
        config([$key.'.versions.R1.oldRead' => false]);
        $this->postJson($url, $resume)->assertStatus(409);
        config([$key.'.versions.R1.oldRead' => true]);
        $this->postJson($url, $resume)->assertOk();

        $this->postJson($url, $payload)->assertOk()->assertJsonPath('attempt_id', $attempt->id);
        $this->postJson($url, ['client_ref' => (string) Str::uuid()] + $payload)->assertStatus(409);
        $url = '/api/v0.3/attempts/'.$attempt->id;
        $this->getJson($url.'/result?locale=es')->assertOk()->assertJsonPath('result.disc.raw_sums.D', 60);
        $this->getJson($url.'/result?locale=en')->assertStatus(409);
        $this->getJson($url.'/report')->assertNotFound();
        $this->getJson($url.'/report-access')->assertNotFound();
        $request = request();
        $view = LocalizedForm::freeResult($request, $attempt);
        $foreign = $request->duplicate();
        $foreign->attributes->set('fm_user_id', 'other-user');
        try {
            LocalizedForm::freeResult($foreign, $attempt);
            $this->fail('Different account received saved DISC scores.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(404, $exception->getStatusCode());
        }
        $this->assertSame('R1', $view['release']);
        $this->assertSame('f1', $view['result_revision']);
        $this->assertSame(60, $view['result']['disc']['raw_sums']['D']);
        $this->assertArrayNotHasKey('report_purchase', $view);
        config([$key.'.current' => 'R1']);
        config([$key.'.versions.R1.scoring' => 'wrong']);
        $this->postJson('/api/v0.3/disc-assessment/results', $payload)->assertStatus(409);
    }
}
