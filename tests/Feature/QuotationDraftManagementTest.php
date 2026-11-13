<?php

namespace Tests\Feature;

use App\Data\Identity\SsoProfile;
use App\Models\CompanyProfile;
use App\Models\DocumentTemplate;
use App\Models\Quotation;
use App\Models\User;
use App\Services\Identity\SsoUserProvisioner;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class QuotationDraftManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_maker_can_create_and_view_draft_with_free_form_html_items(): void
    {
        $maker = $this->userWithRole('quotation-maker');
        $template = $this->template();

        $response = $this->as($maker)->post(route('quotations.store'), $this->payload($template));

        $quotation = Quotation::query()->sole();
        $response->assertRedirect(route('quotations.show', $quotation));
        $this->assertSame('draft', $quotation->status);
        $this->assertNull($quotation->document_id);
        $this->assertTrue($quotation->creator->is($maker));
        $this->assertStringContainsString('<td>Storage / day</td>', $quotation->content_html);
        $this->assertSame(hash('sha256', $quotation->content_html), $quotation->content_sha256);
        $this->assertStringContainsString('TOP 30 days', $quotation->terms_html);
        $this->assertSame(hash('sha256', $quotation->terms_html), $quotation->terms_sha256);
        $this->assertDatabaseCount('quotation_items', 0);
        $this->assertDatabaseCount('quotation_terms', 0);
        $this->assertDatabaseHas('audit_logs', ['action' => 'quotation.created', 'subject_id' => $quotation->getKey()]);

        $this->as($maker)->get(route('quotations.show', $quotation))->assertOk()
            ->assertSee('Storage service')->assertSee('Belum diterbitkan');
    }

    public function test_sender_title_and_customer_address_are_optional(): void
    {
        $maker = $this->userWithRole('quotation-maker');
        $template = $this->template();
        $payload = $this->payload($template);
        $payload['customer_address'] = '';
        $payload['sender_title'] = '';

        $this->as($maker)->post(route('quotations.store'), $payload)
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $quotation = Quotation::query()->sole();
        $this->assertNull($quotation->customer_address);
        $this->assertNull($quotation->sender_title);
    }

    public function test_draft_with_tinymce_table_in_items(): void
    {
        $maker = $this->userWithRole('quotation-maker');
        $template = $this->template();

        $tableCases = [
            'colgroup table' => '<table style="border-collapse: collapse; width: 100%;" border="1"><colgroup><col style="width: 50%;"><col style="width: 50%;"></colgroup><tbody><tr><td><br></td><td><br></td></tr></tbody></table>',
            'with th header' => '<table style="border-collapse: collapse; width: 100%;" border="1"><thead><tr><th scope="col" style="width: 50%;">Item</th><th scope="col" style="width: 50%;">Price</th></tr></thead><tbody><tr><td>A</td><td>100</td></tr></tbody></table>',
            'with cell styles' => '<table style="border-collapse: collapse; width: 100%;" border="1"><tbody><tr><td style="text-align: right; vertical-align: top; width: 50%;">Item</td><td style="background-color: #f0f0f0; border-color: red;">Val</td></tr></tbody></table>',
            'with colspan rowspan' => '<table style="border-collapse: collapse; width: 100%;" border="1"><tbody><tr><td colspan="2">Merged</td></tr><tr><td>1</td><td>2</td></tr></tbody></table>',
            'with paragraph inside cell' => '<table style="border-collapse: collapse; width: 100%;" border="1"><tbody><tr><td><p>Item inside p</p></td><td>100</td></tr></tbody></table>',
            'empty cells' => '<table style="border-collapse: collapse; width: 100%;" border="1"><tbody><tr><td></td><td></td></tr></tbody></table>',
            'with nbsp' => '<table style="border-collapse: collapse; width: 100%;" border="1"><tbody><tr><td>&nbsp;</td><td>&nbsp;</td></tr></tbody></table>',
            'styled table tag' => '<table style="border-collapse: collapse; width: 100%; margin: auto;" border="1"><tbody><tr><td>Item</td><td>100</td></tr></tbody></table>',
        ];

        foreach ($tableCases as $name => $tableHtml) {
            $payload = $this->payload($template);
            $payload['content_html'] = $tableHtml;

            $response = $this->as($maker)->post(route('quotations.store'), $payload);
            $response->assertSessionHasNoErrors();
            $response->assertRedirect();

            $quotation = Quotation::query()->latest()->firstOrFail();
            $previewResponse = $this->as($maker)->get(route('quotations.preview', $quotation));
            $previewResponse->assertOk();
        }
    }

    public function test_signature_block_renders_attention_role_under_attention_name(): void
    {
        $maker = $this->userWithRole('quotation-maker');
        $template = $this->template();
        $template->update([
            'content_html' => DocumentTemplate::LEGACY_CONTENT_HTML.'<div>{{ signature_block }}</div>',
        ]);

        $payload = $this->payload($template);
        $payload['attention_name'] = 'Budi Santoso';
        $payload['attention_role'] = 'Procurement Manager';

        $this->as($maker)->post(route('quotations.store'), $payload)->assertSessionHasNoErrors();
        $quotation = Quotation::query()->latest()->firstOrFail();

        $preview = $this->as($maker)->get(route('quotations.preview', $quotation));
        $preview->assertOk()
            ->assertSee('Budi Santoso')
            ->assertSee('Procurement Manager');
    }

    public function test_quotation_sender_name_takes_user_name_field_not_username(): void
    {
        $maker = $this->userWithRole('quotation-maker');
        $maker->update(['name' => 'Maman Suratman', 'username' => 'superadmin']);

        $signer = $this->userWithRole('quotation-signer');
        $signer->update(['name' => 'Ardhian Widyanto', 'username' => 'ardhian']);

        $template = $this->template();

        // 1. Self sender takes maker->name, not username
        $payload = $this->payload($template);
        $payload['sender_id'] = $maker->id;
        $payload['sender_name'] = 'superadmin';

        $this->as($maker)->post(route('quotations.store'), $payload)->assertSessionHasNoErrors();
        $q1 = Quotation::query()->latest()->firstOrFail();
        $this->assertSame('Maman Suratman', $q1->sender_name);

        // 2. Different sender takes signer->name, not username
        $payload2 = $this->payload($template);
        $payload2['sender_id'] = $signer->id;
        $payload2['sender_name'] = 'ardhian';

        $response2 = $this->as($maker)->post(route('quotations.store'), $payload2);
        $response2->assertSessionHasNoErrors();
        $q2 = Quotation::query()->where('id', '!=', $q1->getKey())->firstOrFail();
        $this->assertSame('Ardhian Widyanto', $q2->sender_name);

        // 3. Document preview and show renders the name field
        $this->as($maker)->get(route('quotations.show', $q2))
            ->assertOk()
            ->assertSee('Ardhian Widyanto');

        $this->as($maker)->get(route('quotations.preview', $q2))
            ->assertOk()
            ->assertSee('Ardhian Widyanto');
    }

    public function test_quotation_sender_name_does_not_change_when_user_logs_in_from_sso(): void
    {
        $maker = $this->userWithRole('quotation-maker');
        $maker->update([
            'sso_issuer' => 'https://sso.example.test',
            'sso_subject' => 'sub-maman-123',
            'name' => 'Maman Suratman',
            'username' => 'superadmin',
        ]);

        $template = $this->template();
        $payload = $this->payload($template);
        $payload['sender_id'] = $maker->id;

        $this->as($maker)->post(route('quotations.store'), $payload)->assertSessionHasNoErrors();
        $quotation = Quotation::query()->latest()->firstOrFail();
        $this->assertSame('Maman Suratman', $quotation->sender_name);

        // Simulate user logging in from SSO where SSO profile sends username in name
        $profile = new SsoProfile(
            issuer: $maker->sso_issuer,
            subject: $maker->sso_subject,
            tenantId: 'tenant-office',
            email: $maker->email,
            name: 'superadmin',
            avatarUrl: null,
            username: 'superadmin',
        );

        $provisioner = app(SsoUserProvisioner::class);
        $updatedUser = $provisioner->provision($profile);

        // User's name in table users does not change
        $this->assertSame('Maman Suratman', $updatedUser->fresh()->name);

        // Quotation's sender_name does not change
        $this->assertSame('Maman Suratman', $quotation->fresh()->sender_name);
    }

    public function obsolete_validation_follows_template_value_types_and_rejects_unknown_keys(): void
    {
        $maker = $this->userWithRole('quotation-maker');
        $template = $this->template();
        $payload = $this->payload($template);
        $payload['items'][0]['values']['description'] = '';
        $payload['items'][0]['values']['unit_price'] = '12,500';
        $payload['items'][0]['values']['available'] = 'yes';
        $payload['items'][0]['values']['rate_40'] = '999';

        $this->as($maker)->post(route('quotations.store'), $payload)
            ->assertSessionHasErrors([
                'items.0.values.description', 'items.0.values.unit_price',
                'items.0.values.available', 'items.0.values.rate_40',
            ]);

        $this->assertDatabaseCount('quotations', 0);
    }

    public function test_only_owner_or_update_any_permission_can_edit_a_draft(): void
    {
        $owner = $this->userWithRole('quotation-maker');
        $otherMaker = $this->userWithRole('quotation-maker');
        $admin = $this->userWithRole('system-admin');
        $template = $this->template();
        $this->as($owner)->post(route('quotations.store'), $this->payload($template));
        $quotation = Quotation::query()->sole();

        $this->as($otherMaker)->get(route('quotations.edit', $quotation))->assertForbidden();
        $this->as($admin)->get(route('quotations.edit', $quotation))->assertOk();

        $payload = $this->payload($template);
        $payload['subject'] = 'Updated by owner';
        $payload['lock_version'] = $quotation->lock_version;
        $this->as($owner)->put(route('quotations.update', $quotation), $payload)
            ->assertRedirect(route('quotations.show', $quotation));
        $this->assertSame('Updated by owner', $quotation->refresh()->subject);
        $this->assertDatabaseHas('audit_logs', ['action' => 'quotation.updated', 'subject_id' => $quotation->getKey()]);
    }

    public function test_non_draft_is_immutable_and_reader_cannot_create(): void
    {
        $maker = $this->userWithRole('quotation-maker');
        $auditor = $this->userWithRole('auditor');
        $template = $this->template();
        $this->as($maker)->post(route('quotations.store'), $this->payload($template));
        $quotation = Quotation::query()->sole();
        $quotation->update(['status' => 'pending_approval']);

        $this->as($maker)->get(route('quotations.edit', $quotation))->assertForbidden();
        $this->as($auditor)->get(route('quotations.index'))->assertOk();
        $this->as($auditor)->get(route('quotations.create'))->assertForbidden();
    }

    public function test_existing_draft_keeps_its_template_snapshot_when_template_changes(): void
    {
        $maker = $this->userWithRole('quotation-maker');
        $template = $this->template();
        $payload = $this->payload($template);
        $payload['closing_text'] = 'Thank you for giving {{company_display_name}} the opportunity.';
        $this->as($maker)->post(route('quotations.store'), $payload);
        $quotation = Quotation::query()->sole();
        $template->update([
            'is_active' => false,
            'content_html' => str_replace('Isi item quotation di sini', 'Template replacement', DocumentTemplate::LEGACY_CONTENT_HTML),
        ]);

        $payload = $this->payload($template);
        $payload['content_html'] = $quotation->content_html;
        $payload['subject'] = 'Snapshot retained';
        $payload['lock_version'] = $quotation->lock_version;
        $this->as($maker)->put(route('quotations.update', $quotation), $payload)->assertSessionHasNoErrors();

        $quotation->refresh();
        $this->assertSame($template->getKey(), $quotation->template_snapshot['template_id']);
        $this->assertStringContainsString('Storage / day', $quotation->content_html);
        $this->assertStringNotContainsString('Template replacement', $quotation->content_html);
    }

    public function test_create_form_requires_active_quotation_template(): void
    {
        $maker = $this->userWithRole('quotation-maker');

        $this->as($maker)->get(route('quotations.create'))->assertOk()
            ->assertSee('Pilih template')
            ->assertSee('data-editor-mode="item"', false)
            ->assertSee('<textarea class="form-control" id="content_html" name="content_html" rows="20" required data-editor-mode="item"></textarea>', false)
            ->assertSee('<textarea class="form-control" id="terms_html" name="terms_html" rows="12" required data-editor-mode="item"></textarea>', false);
        $this->as($maker)->post(route('quotations.store'), [])->assertSessionHasErrors('template_id');
    }

    public function test_authorized_reader_can_preview_watermarked_draft_with_date_and_idr_formatting(): void
    {
        $maker = $this->userWithRole('quotation-maker');
        $basic = $this->userWithRole('office-user');
        $template = $this->template();
        $template->companyProfile->update([
            'address_lines' => ['Alamat lengkap yang ditampilkan'],
            'city' => 'Kota duplikat',
            'postal_code' => '99999',
            'country' => 'ZZ',
        ]);
        $payload = $this->payload($template);
        $payload['closing_text'] = 'Thank you for giving {{company_display_name}} the opportunity.';
        $this->as($maker)->post(route('quotations.store'), $payload);
        $quotation = Quotation::query()->sole();

        $preview = $this->as($maker)->get(route('quotations.preview', $quotation));

        $preview
            ->assertOk()
            ->assertSee('data-testid="quotation-preview"', false)
            ->assertSee('data-template-rendered="true"', false)
            ->assertSee('@page { size: A4 portrait; margin: 17mm 18mm 16mm; }', false)
            ->assertSee('.quotation-page { width: auto; min-height: 254mm; margin: 0; padding: 0 0 6mm; box-shadow: none; }', false)
            ->assertSee('.document-footer { position: fixed; right: 0; bottom: 0; left: 0; margin: 0; transform: none; }', false)
            ->assertSee('display: table-header-group', false)
            ->assertSee('.rate-table th, .rate-table td { padding: 0 2mm 1.8mm;', false)
            ->assertSee('break-inside: avoid', false)
            ->assertSee('DRAFT — nomor belum terbit')
            ->assertSee('Preview draft - bukan dokumen resmi')
            ->assertSee('18 Juli 2026')
            ->assertSee('125000.50')
            ->assertSee('Storage / day')
            ->assertSee('Thank you for giving JBLU the opportunity.')
            ->assertDontSee('Name &amp; signature', false);
        $this->assertSame(1, substr_count((string) $preview->getContent(), 'Customer A'));

        $this->as($basic)->get(route('quotations.preview', $quotation))->assertForbidden();
    }

    public function test_quotation_output_escapes_untrusted_html(): void
    {
        $maker = $this->userWithRole('quotation-maker');
        $template = $this->template();
        $payload = $this->payload($template);
        $payload['subject'] = '<script>alert("xss")</script>';
        $payload['customer_name'] = '<img src=x onerror=alert(1)>';

        $this->as($maker)->post(route('quotations.store'), $payload)->assertSessionHasNoErrors();
        $quotation = Quotation::query()->sole();

        $this->as($maker)->get(route('quotations.preview', $quotation))
            ->assertOk()
            ->assertSee('&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;', false)
            ->assertSee('&lt;img src=x onerror=alert(1)&gt;', false)
            ->assertDontSee('<script>alert("xss")</script>', false)
            ->assertDontSee('<img src=x onerror=alert(1)>', false);
    }

    public function test_official_jblu_logo_has_verified_dimensions_ratio_and_hash(): void
    {
        $path = public_path('static/jblu.png');
        $size = getimagesize($path);

        $this->assertFileExists($path);
        $this->assertSame(896, $size[0]);
        $this->assertSame(755, $size[1]);
        $this->assertEqualsWithDelta(1.187, $size[0] / $size[1], 0.001);
        $this->assertSame('CF7F4C45F4D23C345E35D17A02758D92CD644E2FFE222F23EFE60F025A14DBCC', strtoupper(hash_file('sha256', $path)));
    }

    public function test_stale_edit_does_not_overwrite_a_newer_draft(): void
    {
        $maker = $this->userWithRole('quotation-maker');
        $template = $this->template();
        $this->as($maker)->post(route('quotations.store'), $this->payload($template));
        $quotation = Quotation::query()->sole();
        $newer = $this->payload($template) + ['lock_version' => 0];
        $newer['subject'] = 'Newer edit';
        $this->as($maker)->put(route('quotations.update', $quotation), $newer)->assertSessionHasNoErrors();

        $stale = $this->payload($template) + ['lock_version' => 0];
        $stale['subject'] = 'Stale overwrite';
        $this->as($maker)->put(route('quotations.update', $quotation), $stale)
            ->assertSessionHasErrors('lock_version');

        $this->assertSame('Newer edit', $quotation->refresh()->subject);
        $this->assertSame(1, $quotation->audits()->where('action', 'quotation.updated')->count());
    }

    public function test_create_form_shows_active_template_version_and_loads_template_defaults(): void
    {
        $maker = $this->userWithRole('quotation-maker');
        $template = $this->template();
        $template->update([
            'default_intro_text' => 'Default introduction',
            'default_closing_text' => 'Default closing',
            'default_terms' => ['Term template one', 'Term template two'],
        ]);

        $this->as($maker)->get(route('quotations.create'))
            ->assertOk()
            ->assertSee('Container quotation')
            ->assertSee('v1')
            ->assertSee('Default introduction')
            ->assertSee('Default closing')
            ->assertSee('Term template one');
    }

    public function obsolete_nested_list_items_are_persisted_with_parent_relationship_and_depth_is_enforced(): void
    {
        $maker = $this->userWithRole('quotation-maker');
        $template = $this->template();
        $schema = [
            'presentation' => ['type' => 'nested_list', 'style' => 'unordered', 'content_key' => 'description', 'max_depth' => 2],
            'columns' => [['key' => 'description', 'label' => 'Description', 'value_type' => 'text', 'required' => true]],
        ];
        $template->update(['item_schema' => $schema, 'settings' => $schema]);
        $payload = $this->payload($template);
        $payload['items'] = [
            ['values' => ['description' => 'Parent']],
            ['parent_index' => 0, 'values' => ['description' => 'Child']],
        ];

        $this->as($maker)->post(route('quotations.store'), $payload)
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $quotation = Quotation::query()->sole();
        $this->assertTrue($quotation->items[1]->parent->is($quotation->items[0]));

        $invalid = $payload;
        $invalid['items'][] = ['parent_index' => 1, 'values' => ['description' => 'Too deep']];
        $this->as($maker)->post(route('quotations.store'), $invalid)
            ->assertSessionHasErrors('items.2.parent_index');
    }

    public function test_switching_template_refreshes_snapshot_and_save_preview_redirects_to_preview(): void
    {
        $maker = $this->userWithRole('quotation-maker');
        $first = $this->template();
        $secondSchema = ['columns' => [['key' => 'service', 'label' => 'Service', 'value_type' => 'text', 'required' => true]]];
        $second = $first->companyProfile->templates()->create([
            'type' => 'quotation', 'template_key' => 'service-quotation', 'version' => 2,
            'name' => 'Service quotation', 'status' => 'active',
            'content_html' => DocumentTemplate::LEGACY_CONTENT_HTML.'<p>Service item</p>',
            'settings' => $secondSchema, 'item_schema' => $secondSchema,
        ]);
        $this->as($maker)->post(route('quotations.store'), $this->payload($first));
        $quotation = Quotation::query()->sole();

        $payload = $this->payload($second);
        $payload['items'] = [['values' => ['service' => 'Handling']]];
        $payload['lock_version'] = $quotation->lock_version;
        $payload['submit_action'] = 'preview';

        $this->as($maker)->put(route('quotations.update', $quotation), $payload)
            ->assertRedirect(route('quotations.preview', $quotation));

        $quotation->refresh();
        $this->assertSame($second->getKey(), $quotation->template_id);
        $this->assertSame(2, $quotation->template_snapshot['template_version']);
        $this->assertSame($second->content_html, $quotation->template_snapshot['content_html']);
        $this->assertSame($second->content_sha256, $quotation->template_content_sha256);
        $this->assertStringContainsString('Storage / day', $quotation->content_html);
    }

    public function test_create_form_displays_intro_and_closing_from_template_and_allows_override(): void
    {
        $maker = $this->userWithRole('quotation-maker');
        $template = $this->template();
        $template->update([
            'default_intro_text' => 'Template intro: We offer logistics services',
            'default_closing_text' => 'Template closing: Looking forward to cooperation',
        ]);

        $createResponse = $this->as($maker)->get(route('quotations.create'))->assertOk();
        $createResponse->assertSee('Pengantar quotation (Kalimat Pembuka)');
        $createResponse->assertSee('Penutup quotation (Kalimat Penutup)');
        $createResponse->assertSee('Template intro: We offer logistics services');
        $createResponse->assertSee('Template closing: Looking forward to cooperation');

        $payload = $this->payload($template);
        $payload['intro_text'] = 'Custom Opening: Overridden by user';
        $payload['closing_text'] = 'Custom Closing: Overridden by user';

        $this->as($maker)->post(route('quotations.store'), $payload)->assertRedirect();

        $quotation = Quotation::query()->sole();
        $this->assertSame('Custom Opening: Overridden by user', $quotation->intro_text);
        $this->assertSame('Custom Closing: Overridden by user', $quotation->closing_text);

        $showResponse = $this->as($maker)->get(route('quotations.show', $quotation))->assertOk();
        $showResponse->assertSee('Custom Opening: Overridden by user');
        $showResponse->assertSee('Custom Closing: Overridden by user');

        $previewResponse = $this->as($maker)->get(route('quotations.preview', $quotation))->assertOk();
        $previewResponse->assertSee('Custom Opening: Overridden by user');
        $previewResponse->assertSee('Custom Closing: Overridden by user');
    }

    public function test_maker_can_duplicate_existing_quotation_and_replace_content_data(): void
    {
        $originalMaker = $this->userWithRole('quotation-maker');
        $secondMaker = $this->userWithRole('quotation-maker');
        $auditor = $this->userWithRole('auditor');
        $template = $this->template();

        $payload = $this->payload($template);
        $payload['subject'] = 'Export Rate Offer Q1';
        $payload['customer_name'] = 'PT Pelanggan Lama';
        $payload['intro_text'] = 'Intro format lama';
        $payload['closing_text'] = 'Closing format lama';
        $payload['content_html'] = '<table style="border-collapse: collapse; width: 100%" border="1"><thead><tr><th>Layanan</th><th>Tarif</th></tr></thead><tbody><tr><td>Container 20ft</td><td>1500000</td></tr></tbody></table>';
        $payload['terms_html'] = '<ol><li>Pembayaran 14 hari</li><li>Belum termasuk PPN</li></ol>';

        $this->as($originalMaker)->post(route('quotations.store'), $payload)->assertRedirect();
        $source = Quotation::query()->sole();

        // Simulate source quotation already completed and template archived
        $source->update([
            'status' => 'complete',
            'completed_at' => now(),
            'completed_by' => $originalMaker->getKey(),
        ]);
        $template->update(['is_active' => false, 'status' => 'archived']);

        // Index and show pages display Duplikat action for maker, but not for auditor
        $this->as($secondMaker)->get(route('quotations.index'))
            ->assertOk()
            ->assertSee(route('quotations.duplicate', $source), false);
        $this->as($secondMaker)->get(route('quotations.show', $source))
            ->assertOk()
            ->assertSee(route('quotations.duplicate', $source), false);
        $this->as($auditor)->get(route('quotations.index'))
            ->assertOk()
            ->assertDontSee(route('quotations.duplicate', $source), false);
        $this->as($auditor)->post(route('quotations.duplicate', $source))
            ->assertForbidden();

        // Duplicate quotation as secondMaker
        $duplicateResponse = $this->as($secondMaker)->post(route('quotations.duplicate', $source));
        $this->assertDatabaseCount('quotations', 2);

        $duplicated = Quotation::query()->whereKeyNot($source->getKey())->sole();
        $duplicateResponse->assertRedirect(route('quotations.edit', $duplicated));

        $this->assertSame('draft', $duplicated->status);
        $this->assertNull($duplicated->document_id);
        $this->assertNull($duplicated->completed_at);
        $this->assertTrue($duplicated->creator->is($secondMaker));
        $this->assertSame($source->template_id, $duplicated->template_id);
        $this->assertSame($source->template_snapshot, $duplicated->template_snapshot);
        $this->assertSame($source->content_html, $duplicated->content_html);
        $this->assertSame($source->terms_html, $duplicated->terms_html);
        $this->assertSame('Intro format lama', $duplicated->intro_text);
        $this->assertSame('Closing format lama', $duplicated->closing_text);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'quotation.duplicated',
            'subject_id' => $duplicated->getKey(),
        ]);

        // Edit page loads the duplicated format & content ready to be modified
        $this->as($secondMaker)->get(route('quotations.edit', $duplicated))
            ->assertOk()
            ->assertSee('Export Rate Offer Q1')
            ->assertSee('Container 20ft')
            ->assertSee('Pembayaran 14 hari');

        // User replaces the content data while keeping the table format
        $updatePayload = [
            'template_id' => $duplicated->template_id,
            'quotation_date' => '2026-11-13',
            'subject' => 'Export Rate Offer Q4',
            'customer_name' => 'PT Pelanggan Baru',
            'customer_address' => 'Surabaya',
            'attention_name' => 'Siti',
            'attention_role' => 'Logistics Head',
            'sender_id' => $secondMaker->getKey(),
            'sender_name' => $secondMaker->name,
            'sender_title' => 'Account Executive',
            'currency' => 'IDR',
            'intro_text' => $duplicated->intro_text,
            'closing_text' => $duplicated->closing_text,
            'content_html' => '<table style="border-collapse: collapse; width: 100%" border="1"><thead><tr><th>Layanan</th><th>Tarif</th></tr></thead><tbody><tr><td>Container 20ft</td><td>1750000</td></tr></tbody></table>',
            'terms_html' => $duplicated->terms_html,
            'lock_version' => $duplicated->lock_version,
        ];

        $this->as($secondMaker)->put(route('quotations.update', $duplicated), $updatePayload)
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('quotations.show', $duplicated));

        $duplicated->refresh();
        $this->assertSame('Export Rate Offer Q4', $duplicated->subject);
        $this->assertSame('PT Pelanggan Baru', $duplicated->customer_name);
        $this->assertStringContainsString('1750000', $duplicated->content_html);

        // Source quotation remains untouched
        $source->refresh();
        $this->assertSame('Export Rate Offer Q1', $source->subject);
        $this->assertSame('PT Pelanggan Lama', $source->customer_name);
        $this->assertStringContainsString('1500000', $source->content_html);
    }

    public function test_create_form_can_prefill_from_selected_quotation(): void
    {
        $maker = $this->userWithRole('quotation-maker');
        $template = $this->template();
        $this->as($maker)->post(route('quotations.store'), $this->payload($template))->assertRedirect();
        $source = Quotation::query()->sole();

        $this->as($maker)->get(route('quotations.create', ['duplicate_from' => $source->getKey()]))
            ->assertOk()
            ->assertSee('Storage service')
            ->assertSee('Customer A')
            ->assertSee('Storage / day')
            ->assertSee('TOP 30 days');
    }

    private function template(): DocumentTemplate
    {
        $profile = CompanyProfile::query()->create([
            'company_code' => 'JBLU', 'legal_name' => 'PT JBLU', 'display_name' => 'JBLU',
            'address_lines' => ['Jakarta'], 'city' => 'Jakarta', 'postal_code' => '10110', 'country' => 'ID',
        ]);

        return $profile->templates()->create([
            'type' => 'quotation', 'version' => 1, 'name' => 'Container quotation',
            'settings' => ['columns' => [
                ['key' => 'description', 'label' => 'Description', 'value_type' => 'text', 'required' => true],
                ['key' => 'unit_price', 'label' => 'Unit Price', 'value_type' => 'currency', 'required' => true],
                ['key' => 'available', 'label' => 'Available', 'value_type' => 'boolean', 'required' => false],
            ]],
        ]);
    }

    /** @return array<string, mixed> */
    private function payload(DocumentTemplate $template): array
    {
        return [
            'template_id' => $template->getKey(), 'quotation_date' => '2026-07-18',
            'subject' => 'Storage service', 'customer_name' => 'Customer A',
            'customer_address' => 'Jakarta', 'attention_name' => 'Budi', 'attention_role' => 'Manager',
            'sender_name' => 'Sales JBLU', 'sender_title' => 'Sales Manager', 'currency' => 'IDR',
            'intro_text' => 'Our offer', 'closing_text' => 'Thank you',
            'content_html' => '<table style="border-collapse: collapse; width: 100%" border="1"><tbody><tr><td>Storage / day</td><td>125000.50</td></tr></tbody></table>',
            'terms_html' => '<ol><li>TOP 30 days</li><li>VAT excluded</li></ol>',
            'items' => [['values' => ['description' => 'Storage / day', 'unit_price' => '125000.50', 'available' => 'true']]],
            'terms' => ['TOP 30 days', 'VAT excluded'],
        ];
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function as(User $user): self
    {
        return $this->actingAs($user)->withSession(['office.sso.tokens' => [
            'access_token' => 'encrypted', 'refresh_token' => null,
            'expires_at' => time() + 3600, 'authenticated_at' => time(),
        ]]);
    }
}
