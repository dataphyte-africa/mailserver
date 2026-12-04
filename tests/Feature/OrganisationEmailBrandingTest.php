<?php

namespace Tests\Feature;

use App\Mail\NewsletterMailable;
use App\Models\Campaign;
use App\Models\EntryModel;
use App\Models\Organisation;
use App\Models\Product;
use App\Models\Subscriber;
use App\Services\Newsletter\NewsletterBanner;
use Statamic\Facades\Collection as StatamicCollection;
use Statamic\Facades\Blueprint;
use Tests\TestCase;

class OrganisationEmailBrandingTest extends TestCase
{
    public function test_product_can_override_past_newsletters_link_and_clear_it(): void
    {
        $product = new Product(['past_newsletters_url' => 'https://example.org/newsletters']);
        $campaign = new Campaign(['organisation_id' => 42, 'collection' => 'foundation_newsletters']);
        $campaign->setRelation('product', $product);
        $urls = app(\App\Services\Newsletter\NewsletterPublicUrlService::class);
        $this->assertSame('https://example.org/newsletters', $urls->archiveUrl($campaign));
        $product->past_newsletters_url = null;
        $fallback = $urls->archiveUrl($campaign);
        $this->assertStringContainsString('/newsletter-archive/42/foundation_newsletters', $fallback);
        $product->past_newsletters_url = 'javascript:alert(1)';
        $this->assertSame($fallback, $urls->archiveUrl($campaign));
    }

    public function test_missing_legacy_banner_falls_back_to_uploaded_product_banner(): void
    {
        $banners = app(NewsletterBanner::class);
        $product = new Product(['banner_path' => 'product-branding/1/banner.png']);
        $url = $banners->imageUrl(url('/storage/missing-legacy-banner.gif'))
            ?: $banners->defaultUrl($product, null);
        $this->assertStringContainsString('/storage/product-branding/1/banner.png?v=', $url);
        $this->assertNull($banners->availableUrl(url('/storage/missing-legacy-banner.gif')));
        $this->assertSame('https://external.example/banner.png', $banners->availableUrl('https://external.example/banner.png'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Support\Facades\Storage::fake('public');
        foreach (['organisation-branding/1/logo.png','organisation-branding/1/banner.png','product-branding/1/banner.png','organisation-branding/foundation/banner.png','product-branding/bytes/banner.png','product-branding/update/banner.png'] as $path) {
            \Illuminate\Support\Facades\Storage::disk('public')->put($path, 'image-fixture');
        }
    }

    public function test_campaign_uses_organisation_profile_as_email_branding_fallback(): void
    {
        $organisation = Organisation::query()->create([
            'name' => 'Insight', 'slug' => 'insight', 'status' => 'active',
            'primary_collection_handle' => 'insight_newsletters',
            'logo_path' => 'organisation-branding/1/logo.png',
            'banner_path' => 'organisation-branding/1/banner.png',
            'brand_primary_color' => '#123456',
            'brand_secondary_color' => '#ABCDEF',
            'addresses' => [
                ['label' => 'Nigeria', 'address' => '1 Insight Road, Lagos'],
                ['label' => 'UK', 'address' => '34 Example Road, London'],
            ],
            'website_url' => 'https://insight.example.test',
            'social_links' => ['linkedin' => 'https://linkedin.example.test/insight'],
        ]);
        $product = Product::query()->create([
            'organisation_id' => $organisation->id, 'name' => 'Data Dive', 'slug' => 'data-dive',
            'status' => 'active', 'product_type' => 'newsletter',
            'primary_collection_handle' => 'insight_newsletters',
        ]);
        $campaign = Campaign::query()->create([
            'organisation_id' => $organisation->id, 'product_id' => $product->id,
            'collection' => 'insight_newsletters', 'name' => 'Demo', 'subject' => 'Demo',
            'status' => 'draft',
        ]);
        $subscriber = Subscriber::factory()->create();

        $with = (new NewsletterMailable($campaign, $subscriber, 'demo'))->content()->with;

        $this->assertStringContainsString('/storage/organisation-branding/1/logo.png?v=', $with['collectionLogo']);
        $this->assertStringContainsString('/storage/organisation-branding/1/banner.png?v=', $with['heroImageUrl']);
        $this->assertSame('#123456', $with['headerColor']);
        $this->assertSame('https://insight.example.test', $with['footerConfig']['website_url']);
        $this->assertSame('https://linkedin.example.test/insight', $with['footerConfig']['social_links']['linkedin']);
        $this->assertSame($organisation->publicAddresses(), $with['footerConfig']['offices']);
    }

    public function test_product_banner_overrides_organisation_banner_and_can_fall_back_again(): void
    {
        $organisation = Organisation::query()->create([
            'name' => 'Insight', 'slug' => 'insight', 'status' => 'active',
            'banner_path' => 'organisation-branding/1/banner.png',
        ]);
        $product = Product::query()->create([
            'organisation_id' => $organisation->id, 'name' => 'Marina and Maitama',
            'slug' => 'marina-maitama', 'status' => 'active', 'product_type' => 'newsletter',
            'banner_path' => 'product-branding/1/banner.png',
        ]);
        $campaign = Campaign::query()->create([
            'organisation_id' => $organisation->id, 'product_id' => $product->id,
            'collection' => 'insight_newsletters', 'name' => 'Demo', 'subject' => 'Demo', 'status' => 'draft',
        ]);
        $subscriber = Subscriber::factory()->create();

        $with = (new NewsletterMailable($campaign, $subscriber, 'demo'))->content()->with;
        $this->assertStringContainsString('/storage/product-branding/1/banner.png?v=', $with['heroImageUrl']);

        $product->update(['banner_path' => null]);
        $with = (new NewsletterMailable($campaign->fresh(), $subscriber, 'demo'))->content()->with;
        $this->assertStringContainsString('/storage/organisation-branding/1/banner.png?v=', $with['heroImageUrl']);
    }

    public function test_hero_image_link_only_accepts_https_urls(): void
    {
        $banner = app(NewsletterBanner::class);

        $this->assertSame('https://example.org/story', $banner->linkUrl('https://example.org/story'));
        $this->assertNull($banner->linkUrl('http://example.org/story'));
        $this->assertNull($banner->linkUrl('javascript:alert(1)'));
    }

    public function test_migrated_academy_template_receives_entry_cta_and_organisation_branding(): void
    {
        StatamicCollection::make('academy_newsletters')->title('Academy Newsletters')->save();
        Blueprint::make('datalab')->setNamespace('collections.academy_newsletters')
            ->setContents(['sections' => ['main' => ['fields' => []]]])->save();
        $organisation = Organisation::query()->create([
            'name' => 'Dataphyte Academy', 'slug' => 'academy-newsletters', 'status' => 'active',
            'primary_collection_handle' => 'academy_newsletters', 'brand_primary_color' => '#0f766e',
        ]);
        $product = Product::query()->create([
            'organisation_id' => $organisation->id, 'name' => 'DataLab',
            'slug' => 'academy-newsletters-datalab', 'status' => 'active', 'product_type' => 'newsletter',
            'primary_collection_handle' => 'academy_newsletters', 'blueprint_handle' => 'datalab',
        ]);
        $entry = EntryModel::query()->create([
            'site' => 'default', 'collection' => 'academy_newsletters', 'blueprint' => 'datalab',
            'slug' => 'academy-issue', 'date' => '2026-10-19', 'published' => true,
            'data' => [
                'title' => 'Academy issue', 'subject' => 'Academy issue',
                'template' => 'emails.academy.datalab', 'content' => '<p>Academy update</p>',
                'cta_text' => 'Explore Academy', 'cta_url' => 'https://academy.dataphyte.com/data',
            ],
        ]);
        $campaign = Campaign::query()->create([
            'organisation_id' => $organisation->id, 'product_id' => $product->id,
            'entry_id' => $entry->id, 'collection' => 'academy_newsletters',
            'name' => 'Academy issue', 'subject' => 'Academy issue', 'status' => 'draft',
        ]);

        $content = (new NewsletterMailable($campaign, Subscriber::factory()->create(), 'academy-test'))->content();

        $this->assertSame('emails.academy.datalab', $content->view);
        $this->assertSame('Explore Academy', $content->with['ctaText']);
        $this->assertSame('https://academy.dataphyte.com/data', $content->with['ctaUrl']);
        $this->assertSame('#0f766e', $content->with['headerColor']);
        $this->assertSame('emails.partials.academy.footer', $content->with['footerPartial']);
        $this->assertStringContainsString('Explore Academy', (new NewsletterMailable(
            $campaign, Subscriber::factory()->create(), 'academy-render-test'
        ))->render());
    }

    public function test_entry_one_time_image_and_link_override_product_default(): void
    {
        StatamicCollection::make('insight_newsletters')->title('Insight Newsletters')->save();
        Blueprint::make('marina_maitama')->setNamespace('collections.insight_newsletters')
            ->setContents(['sections' => ['main' => ['fields' => []]]])->save();
        $organisation = Organisation::query()->create([
            'name' => 'Insight', 'slug' => 'insight', 'status' => 'active',
        ]);
        $product = Product::query()->create([
            'organisation_id' => $organisation->id, 'name' => 'Marina and Maitama',
            'slug' => 'marina-maitama', 'status' => 'active', 'product_type' => 'newsletter',
            'primary_collection_handle' => 'insight_newsletters', 'blueprint_handle' => 'marina_maitama',
            'banner_path' => 'product-branding/1/banner.png',
        ]);
        $entry = EntryModel::query()->create([
            'site' => 'default', 'collection' => 'insight_newsletters',
            'blueprint' => 'marina_maitama', 'slug' => 'one-time-banner',
            'date' => '2026-10-19', 'published' => true,
            'data' => [
                'title' => 'One-time issue', 'subject' => 'One-time issue',
                'hero_image_override_url' => 'https://example.org/issue.png',
                'hero_image_link_url' => 'https://example.org/story',
            ],
        ]);
        $campaign = Campaign::query()->create([
            'organisation_id' => $organisation->id, 'product_id' => $product->id,
            'entry_id' => $entry->id, 'collection' => 'insight_newsletters',
            'name' => 'Demo', 'subject' => 'Demo', 'status' => 'draft',
        ]);

        $with = (new NewsletterMailable($campaign, Subscriber::factory()->create(), 'demo'))->content()->with;
        $this->assertSame('https://example.org/issue.png', $with['heroImageUrl']);
        $this->assertSame('https://example.org/story', $with['heroImageLinkUrl']);
    }

    public function test_foundation_activities_uses_its_own_layout_with_archive_and_issue_banner(): void
    {
        StatamicCollection::make('foundation_newsletters')->title('Foundation Newsletters')->save();
        Blueprint::make('activities')->setNamespace('collections.foundation_newsletters')
            ->setContents(['sections' => ['main' => ['fields' => []]]])->save();
        $organisation = Organisation::query()->create([
            'name' => 'Dataphyte Foundation', 'slug' => 'foundation', 'status' => 'active',
            'primary_collection_handle' => 'foundation_newsletters',
            'banner_path' => 'organisation-branding/foundation/banner.png',
        ]);
        $product = Product::query()->create([
            'organisation_id' => $organisation->id, 'name' => 'Behind the Bytes',
            'slug' => 'foundation-newsletters-activities', 'status' => 'active',
            'product_type' => 'newsletter', 'primary_collection_handle' => 'foundation_newsletters',
            'blueprint_handle' => 'activities', 'banner_path' => 'product-branding/bytes/banner.png',
        ]);
        $entry = EntryModel::query()->create([
            'site' => 'default', 'collection' => 'foundation_newsletters', 'blueprint' => 'activities',
            'slug' => 'bytes-issue', 'date' => '2026-10-22', 'published' => true,
            'data' => [
                'title' => 'Behind the Bytes', 'subject' => 'Behind the Bytes',
                'template' => 'emails.foundation.activities',
                'content' => '<h3>Dear reader</h3><p>Foundation news</p><h3><strong>Read the update</strong></h3>',
                'hero_image_override_url' => 'https://example.org/bytes.png',
                'hero_image_link_url' => 'https://example.org/story',
                'cta_text' => 'Read more', 'cta_url' => 'https://example.org/more',
            ],
        ]);
        $campaign = Campaign::query()->create([
            'organisation_id' => $organisation->id, 'product_id' => $product->id,
            'entry_id' => $entry->id, 'collection' => 'foundation_newsletters',
            'name' => 'Behind the Bytes', 'subject' => 'Behind the Bytes', 'status' => 'sent',
            'sent_at' => now(),
        ]);

        $mail = new NewsletterMailable($campaign, Subscriber::factory()->create(), 'foundation-test');
        $content = $mail->content();
        $this->assertSame('emails.foundation.activities', $content->view);
        $this->assertSame('Behind the Bytes', $content->with['productName']);
        $this->assertSame('https://example.org/bytes.png', $content->with['heroImageUrl']);
        $this->assertSame('https://example.org/story', $content->with['heroImageLinkUrl']);
        $html = $mail->render();
        $this->assertStringContainsString('View in browser', $html);
        $this->assertStringContainsString('Past newsletters', $html);
        $this->assertStringContainsString('Read more', $html);
        $this->assertStringNotContainsString('font-size:27px', $html);
        $this->assertStringNotContainsString('BEHIND THE BYTES', $html);
        $this->assertStringContainsString('padding:22px 40px 0;font-family:', $html);
        $this->assertMatchesRegularExpression('/<h3[^>]*font-size:16px[^>]*font-weight:600/s', $html);
        $this->assertMatchesRegularExpression('/<strong[^>]*font-weight:600/s', $html);
        $this->get(route('newsletter.archive.index', [$organisation, 'foundation_newsletters', $product]))
            ->assertOk()->assertSee(route('newsletter.archive.show', $campaign), false);
        $this->get(route('newsletter.archive.show', $campaign))->assertOk();

        $campaign->update(['entry_id' => null]);
        $fallback = (new NewsletterMailable($campaign->fresh(), Subscriber::factory()->create(), 'fallback'))->content()->with;
        $this->assertStringContainsString('/storage/product-branding/bytes/banner.png?v=', $fallback['heroImageUrl']);
        $product->update(['banner_path' => null]);
        $organisationFallback = (new NewsletterMailable($campaign->fresh(), Subscriber::factory()->create(), 'organisation-fallback'))->content()->with;
        $this->assertStringContainsString('/storage/organisation-branding/foundation/banner.png?v=', $organisationFallback['heroImageUrl']);
    }

    public function test_foundation_update_uses_its_own_template_and_product_customisation(): void
    {
        StatamicCollection::make('foundation_newsletters')->title('Foundation Newsletters')->save();
        Blueprint::make('weekly')->setNamespace('collections.foundation_newsletters')
            ->setContents(['sections' => ['main' => ['fields' => []]]])->save();
        $organisation = Organisation::query()->create([
            'name' => 'Dataphyte Foundation', 'slug' => 'foundation', 'status' => 'active',
            'primary_collection_handle' => 'foundation_newsletters',
            'banner_path' => 'organisation-branding/foundation/banner.png',
        ]);
        $product = Product::query()->create([
            'organisation_id' => $organisation->id, 'name' => 'Foundation Update',
            'slug' => 'foundation-newsletters-weekly', 'status' => 'active',
            'product_type' => 'newsletter', 'primary_collection_handle' => 'foundation_newsletters',
            'blueprint_handle' => 'weekly', 'banner_path' => 'product-branding/update/banner.png',
        ]);
        $entry = EntryModel::query()->create([
            'site' => 'default', 'collection' => 'foundation_newsletters', 'blueprint' => 'weekly',
            'slug' => 'foundation-update-issue', 'date' => '2026-10-22', 'published' => true,
            'data' => [
                'title' => 'Foundation Update issue', 'subject' => 'Foundation Update issue',
                'template' => 'emails.foundation.weekly', 'content' => '<p>Foundation update</p>',
                'author' => ['statamic-user-id'], 'byline' => 'Foundation Editorial Team',
                'hero_image_link_url' => 'https://example.org/foundation',
                'cta_text' => 'Read the update', 'cta_url' => 'https://example.org/update',
            ],
        ]);
        $campaign = Campaign::query()->create([
            'organisation_id' => $organisation->id, 'product_id' => $product->id,
            'entry_id' => $entry->id, 'collection' => 'foundation_newsletters',
            'name' => 'Foundation Update issue', 'subject' => 'Foundation Update issue',
            'status' => 'sent', 'sent_at' => now(),
        ]);

        $mail = new NewsletterMailable($campaign, Subscriber::factory()->create(), 'foundation-update-test');
        $content = $mail->content();
        $this->assertSame('emails.foundation.weekly', $content->view);
        $this->assertSame('Foundation Update', $content->with['productName']);
        $this->assertSame('Foundation Editorial Team', $content->with['author']);
        $this->assertStringContainsString('/storage/product-branding/update/banner.png?v=', $content->with['heroImageUrl']);
        $this->assertSame('https://example.org/foundation', $content->with['heroImageLinkUrl']);
        $this->assertSame('https://example.org/update', $content->with['ctaUrl']);
        $this->assertStringContainsString('Read the update', $mail->render());
        $this->assertStringNotContainsString('View in browser', $mail->render());
        $this->assertStringNotContainsString('Past newsletters', $mail->render());

        $this->actingAs(\Statamic\Facades\User::findByEmail('admin@mailserver.test'), config('statamic.users.guards.cp', 'web'));
        $this->withoutMiddleware(\Statamic\Http\Middleware\CP\CountUsers::class);
        $this->get(cp_route('newsletter.campaigns.preview', $campaign))
            ->assertOk()
            ->assertDontSee('Foundation Editorial Team')
            ->assertSee('Product:')
            ->assertSee('Foundation Update')
            ->assertDontSee('Template: <code', false);
    }
}
