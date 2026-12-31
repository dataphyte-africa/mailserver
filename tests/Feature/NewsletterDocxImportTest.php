<?php

namespace Tests\Feature;

use App\Models\EntryModel;
use App\Models\Organisation;
use App\Models\OrganisationUserScope;
use App\Contracts\Authorization\StatamicUserIdentityBridgeInterface;
use App\Services\Newsletter\NewsletterProductSetup;
use App\Services\Platform\CpOperatorScope;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Statamic\Facades\AssetContainer;
use Statamic\Facades\User;
use Statamic\Http\Middleware\CP\CountUsers;
use Tests\CreatesApplication;
use ZipArchive;

class NewsletterDocxImportTest extends TestCase
{
    use CreatesApplication, DatabaseTransactions;

    public function test_docx_import_creates_an_unpublished_product_entry_with_an_isolated_image(): void
    {
        Mail::fake();
        foreach (['newsletter_assets_foundation', 'newsletter_assets_insight', 'assets'] as $handle) {
            Storage::fake($handle);
            AssetContainer::make($handle)->title($handle)->disk($handle)->save();
        }
        $this->withoutMiddleware(CountUsers::class);
        $this->withoutMiddleware(\Statamic\Http\Middleware\CP\Authorize::class);
        $this->withoutMiddleware(\Statamic\Http\Middleware\CP\AuthenticateSession::class);
        $this->actingAs(User::findByEmail('admin@mailserver.test'));
        $organisation = Organisation::create(['name' => 'Foundation', 'slug' => 'foundation-newsletters', 'status' => 'active',
            'primary_collection_handle' => 'foundation_newsletters']);
        $product = app(NewsletterProductSetup::class)->create($organisation, 'Brief', 'Test issue');
        $path = $this->makeDocx();

        try {
            $this->get(cp_route('newsletter-docx.form', $product))->assertOk();
            $this->post(cp_route('newsletter-docx.store', $product), [
                'document' => new UploadedFile($path, 'issue.docx',
                    'application/vnd.openxmlformats-officedocument.wordprocessingml.document', null, true),
            ])->assertSessionHasNoErrors()->assertRedirect();

            $entry = EntryModel::where('collection', $product->primary_collection_handle)
                ->where('blueprint', $product->blueprint_handle)->sole();
            $this->assertFalse((bool) $entry->published);
            $this->assertSame('Test headline', $entry->data['title']);
            $this->assertStringContainsString('statamic://asset::newsletter_assets_foundation::', $entry->data['content']);
            $this->assertTrue(AssetContainer::find('newsletter_assets_foundation')->asset(
                preg_match('~statamic://asset::newsletter_assets_foundation::([^" ]+)~', $entry->data['content'], $matches) ? $matches[1] : ''
            ) !== null);
            $this->assertContains('image', \Statamic\Facades\Blueprint::find('collections.foundation_newsletters.'.$product->blueprint_handle)
                ->field('content')->get('buttons'));
            Mail::assertNothingSent();
        } finally {
            unlink($path);
        }
    }

    public function test_manager_sees_only_their_organisations_imports_and_cannot_publish(): void
    {
        config(['platform.organisation_team_enabled' => true]);
        Mail::fake();
        foreach (['newsletter_assets_foundation', 'newsletter_assets_insight', 'assets'] as $handle) {
            Storage::fake($handle);
            AssetContainer::make($handle)->title($handle)->disk($handle)->save();
        }
        $this->withoutMiddleware(CountUsers::class);
        $this->withoutMiddleware(\Statamic\Http\Middleware\CP\Authorize::class);
        $this->withoutMiddleware(\Statamic\Http\Middleware\CP\AuthenticateSession::class);
        $this->withoutMiddleware(\App\Http\Middleware\EnforceCpCollectionOwnership::class);
        $foundation = Organisation::create(['name' => 'Foundation', 'slug' => 'foundation-newsletters', 'status' => 'active',
            'primary_collection_handle' => 'foundation_newsletters']);
        $insight = Organisation::create(['name' => 'Insight', 'slug' => 'insight-newsletters', 'status' => 'active',
            'primary_collection_handle' => 'insight_newsletters']);
        $own = app(NewsletterProductSetup::class)->create($foundation, 'Brief', 'Test issue');
        $foreign = app(NewsletterProductSetup::class)->create($insight, 'Other', 'Foreign issue');
        $operator = User::make()->id((string) Str::uuid())->email(Str::uuid().'@example.test')->assignRole('scoped_operator');
        $operator->save();
        $path = $this->makeDocx();

        try {
            $identity = app(StatamicUserIdentityBridgeInterface::class)->provision($operator);
            OrganisationUserScope::create(['user_id' => $identity->id, 'organisation_id' => $foundation->id,
                'scope_role' => 'organisation_admin', 'status' => 'active']);
            $this->actingAs($operator, config('statamic.users.guards.cp', 'web'))
                ->withSession([CpOperatorScope::ACTIVE_ORGANISATION_SESSION_KEY => $foundation->id]);
            $this->get(cp_route('newsletter-docx.index'))->assertOk()->assertSee($own->name)->assertDontSee($foreign->name);
            $this->get(cp_route('newsletter-docx.form', $foreign))->assertForbidden();
            $this->post(cp_route('newsletter-docx.store', $foreign), ['document' => new UploadedFile($path, 'issue.docx',
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document', null, true)])->assertForbidden();
            $this->get(cp_route('newsletter-docx.form', $own))->assertOk();
            $this->post(cp_route('newsletter-docx.store', $own), ['document' => new UploadedFile($path, 'issue.docx',
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document', null, true)])
                ->assertSessionHasNoErrors()->assertRedirect();
            $entry = EntryModel::where('blueprint', $own->blueprint_handle)->sole();
            $this->get(route('team.entry', [$own, $entry->id]))->assertOk()->assertSee('Imported issue preview');
            $this->post(route('team.entry.publish', [$own, $entry->id]), ['confirm' => '1'])->assertForbidden();
            Mail::assertNothingSent();
        } finally {
            $operator->delete();
            unlink($path);
        }
    }

    private function makeDocx(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'issue-docx-');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('word/document.xml', <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"><w:body>
<w:p><w:pPr><w:pStyle w:val="Title"/></w:pPr><w:r><w:t>Test headline</w:t></w:r></w:p>
<w:p><w:r><w:t>Test content</w:t></w:r></w:p>
<w:p><w:r><w:drawing><a:blip r:embed="rImage"/></w:drawing></w:r></w:p>
</w:body></w:document>
XML);
        $zip->addFromString('word/_rels/document.xml.rels', <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Relationships><Relationship Id="rImage" Target="media/image1.png"/></Relationships>
XML);
        $zip->addFromString('word/media/image1.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/5e8AAAAASUVORK5CYII='));
        $zip->close();

        return $path;
    }
}
