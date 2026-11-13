@extends('layouts.back.master')

@section('title', $quotation->exists ? 'Edit Draft Quotation' : 'Buat Draft Quotation')

@section('content')
@php
    $isEdit = $quotation->exists;
    $sourceQuotation = $sourceQuotation ?? null;
    $sourceQuotations = $sourceQuotations ?? collect();
    $selected = old('template_id', $selectedTemplateId ?: $templates->first()?->getKey());
    $templateDefaults = $templates->mapWithKeys(fn ($template) => [$template->getKey() => [
        'intro_text' => $template->default_intro_text,
        'closing_text' => $template->default_closing_text,
        'terms' => $template->default_terms,
    ]]);
    $templateSettings = $templates->mapWithKeys(fn ($template) => [$template->getKey() => [
        'defaults' => [
            'intro_text' => $template->default_intro_text,
            'closing_text' => $template->default_closing_text,
            'terms' => $template->default_terms,
        ],
    ]]);
    if ($quotation->exists || $quotation->template_id) {
        $templateSettings[$quotation->template_id] = [
            'defaults' => ['intro_text' => null, 'closing_text' => null, 'terms' => []],
        ];
    }
@endphp
<div class="page-header d-print-none"><div class="container-xl"><div class="page-pretitle">Quotation</div><h1 class="page-title">{{ $isEdit ? 'Edit draft quotation' : 'Buat draft quotation' }}</h1></div></div>
<div class="page-body"><div class="container-xl">
@if(! $isEdit && $sourceQuotations->isNotEmpty())
<form method="GET" action="{{ route('quotations.create') }}" class="card mb-3">
    <div class="card-body">
        <div class="row g-2 align-items-end">
            <div class="col-md">
                <label class="form-label" for="duplicate_from">Duplikat format dari quotation sebelumnya (opsional)</label>
                <select class="form-select" id="duplicate_from" name="duplicate_from">
                    <option value="">— Buat dari template kosong —</option>
                    @foreach($sourceQuotations as $item)
                        <option value="{{ $item->getKey() }}" @selected($sourceQuotation?->is($item))>
                            {{ $item->document?->number ?? 'DRAFT' }} · {{ $item->quotation_date->format('d M Y') }} · {{ $item->subject }} ({{ $item->customer_name }})
                        </option>
                    @endforeach
                </select>
            </div>
            <div class="col-auto">
                <button type="submit" class="btn btn-outline-primary">Gunakan format quotation</button>
            </div>
        </div>
    </div>
</form>
@endif
<form method="POST" action="{{ $isEdit ? route('quotations.update', $quotation) : route('quotations.store') }}" id="quotation-form">
    @csrf @if($isEdit) @method('PUT') @endif
    @if($isEdit)<input type="hidden" name="lock_version" value="{{ $quotation->lock_version }}">@endif
    @if($sourceQuotation)<input type="hidden" name="source_quotation_id" value="{{ $sourceQuotation->getKey() }}">@endif
    <div class="card mb-3"><div class="card-header"><h2 class="card-title">Identitas quotation</h2></div><div class="card-body"><div class="row g-3">
        <div class="col-md-6"><label class="form-label" for="template_id">Template aktif</label><select class="form-select" id="template_id" name="template_id" required @disabled($templates->isEmpty())><option value="">Pilih template</option>@foreach($templates as $template)<option value="{{ $template->getKey() }}" @selected($selected === $template->getKey())>{{ $template->name }} · v{{ $template->version }} · {{ $template->companyProfile->display_name }}</option>@endforeach</select><div class="form-hint">Versi template dan branding disimpan sebagai snapshot quotation.</div></div>
        <div class="col-md-3"><label class="form-label" for="quotation_date">Tanggal</label><input class="form-control" type="date" id="quotation_date" name="quotation_date" value="{{ old('quotation_date', $quotation->quotation_date?->format('Y-m-d')) }}" required></div>
        <div class="col-md-3"><label class="form-label" for="currency">Mata uang</label><input class="form-control" id="currency" name="currency" maxlength="3" value="{{ old('currency', $quotation->currency ?: 'IDR') }}" required></div>
        <div class="col-12"><label class="form-label" for="subject">Subjek</label><input class="form-control" id="subject" name="subject" maxlength="255" value="{{ old('subject', $quotation->subject) }}" required></div>
        <div class="col-md-6"><label class="form-label" for="customer_name">Pelanggan</label><input class="form-control" id="customer_name" name="customer_name" maxlength="255" value="{{ old('customer_name', $quotation->customer_name) }}" required></div>
        <div class="col-md-6"><label class="form-label" for="customer_address">Alamat pelanggan</label><textarea class="form-control" id="customer_address" name="customer_address" required>{{ old('customer_address', $quotation->customer_address) }}</textarea></div>
        <div class="col-md-6"><label class="form-label" for="attention_name">Attention</label><input class="form-control" id="attention_name" name="attention_name" value="{{ old('attention_name', $quotation->attention_name) }}"></div>
        <div class="col-md-6"><label class="form-label" for="attention_role">Jabatan attention</label><input class="form-control" id="attention_role" name="attention_role" value="{{ old('attention_role', $quotation->attention_role) }}"></div>
        <div class="col-md-6">
            <label class="form-label" for="sender_id">Pengirim &amp; Penanda Tangan</label>
            <select class="form-select" id="sender_id" name="sender_id" required>
                @foreach($senders as $userOption)
                    <option value="{{ $userOption->id }}" 
                        data-name="{{ $userOption->name }}" 
                        @selected((int) old('sender_id', $quotation->sender_id ?: ($quotation->created_by ?: auth()->id())) === (int) $userOption->id)>
                        {{ $userOption->name }} ({{ $userOption->username ?: $userOption->email }}){{ $userOption->id === auth()->id() ? ' — (Diri sendiri)' : '' }}
                    </option>
                @endforeach
            </select>
            <div id="sender-notice" class="form-hint mt-1"></div>
        </div>
        <div class="col-md-3">
            <label class="form-label" for="sender_name">Nama pada Dokumen</label>
            <input class="form-control" id="sender_name" name="sender_name" value="{{ old('sender_name', $quotation->sender?->name ?? ($quotation->sender_name ?: auth()->user()->name)) }}" readonly required>
            <div class="form-hint">Diambil dari field Nama user pengirim.</div>
        </div>
        <div class="col-md-3">
            <label class="form-label" for="sender_title">Jabatan pengirim</label>
            <input class="form-control" id="sender_title" name="sender_title" value="{{ old('sender_title', $quotation->sender_title) }}">
        </div>
    </div></div></div>
    <div class="card mb-3">
        <div class="card-header d-flex align-items-center justify-content-between">
            <h2 class="card-title mb-0">Pengantar quotation (Kalimat Pembuka)</h2>
            <button type="button" class="btn btn-sm btn-outline-secondary" id="reset-intro-btn">Muat ulang dari template</button>
        </div>
        <div class="card-body">
            <label class="form-label" for="intro_text">Kalimat pengantar / pembuka</label>
            <textarea class="form-control" id="intro_text" name="intro_text" rows="4" placeholder="Masukkan kalimat pengantar / pembuka quotation...">{{ old('intro_text', $quotation->intro_text ?? $templates->firstWhere('id', $selected)?->default_intro_text) }}</textarea>
            <div class="form-hint">Kalimat pembuka sebelum daftar item quotation. Nilai awal dimuat dari template aktif dan dapat disesuaikan / dioverride khusus untuk quotation ini.</div>
        </div>
    </div>
    <div class="card mb-3"><div class="card-header"><h2 class="card-title">Item quotation</h2></div><div class="card-body"><label class="form-label" for="content_html">Isi item</label><textarea class="form-control" id="content_html" name="content_html" rows="20" required data-editor-mode="item">{{ old('content_html', $quotation->content_html ?? '') }}</textarea><div class="form-hint">Editor ini hanya untuk item quotation. Buat tabel, daftar, dan format item secara bebas; hasilnya disimpan sebagai HTML yang telah disanitasi.</div><div class="alert alert-warning mt-2 d-none" id="tinymce-fallback" role="status">Editor visual tidak dapat dimuat. Konten item masih dapat diedit sebagai HTML source.</div></div></div>
    <div class="card mb-3"><div class="card-header"><h2 class="card-title">Terms quotation</h2></div><div class="card-body"><label class="form-label" for="terms_html">Isi terms</label><textarea class="form-control" id="terms_html" name="terms_html" rows="12" required data-editor-mode="item">{{ old('terms_html', $quotation->terms_html ?? '') }}</textarea><div class="form-hint">Editor ini hanya untuk terms quotation. Gunakan daftar, tabel, atau format HTML lain sesuai kebutuhan.</div></div></div>
    <div class="card mb-3">
        <div class="card-header d-flex align-items-center justify-content-between">
            <h2 class="card-title mb-0">Penutup quotation (Kalimat Penutup)</h2>
            <button type="button" class="btn btn-sm btn-outline-secondary" id="reset-closing-btn">Muat ulang dari template</button>
        </div>
        <div class="card-body">
            <label class="form-label" for="closing_text">Kalimat penutup</label>
            <textarea class="form-control" id="closing_text" name="closing_text" rows="4" placeholder="Masukkan kalimat penutup quotation...">{{ old('closing_text', $quotation->closing_text ?? $templates->firstWhere('id', $selected)?->default_closing_text) }}</textarea>
            <div class="form-hint">Kalimat penutup setelah terms quotation. Nilai awal dimuat dari template aktif dan dapat disesuaikan / dioverride khusus untuk quotation ini.</div>
        </div>
    </div>
    <div class="text-end"><button class="btn me-2" type="submit" name="submit_action" value="preview" @disabled($templates->isEmpty())>Simpan &amp; preview</button><button class="btn btn-primary" type="submit" name="submit_action" value="save" @disabled($templates->isEmpty())>Simpan draft</button></div>
</form></div></div>
@endsection

@push('scripts')
<script src="{{ asset('libs/tinymce/tinymce.min.js') }}"></script>
<script src="{{ asset('js/quotation-template-editor.js') }}"></script>
<script>
(() => {
    const templates = @json($templateSettings);
    const templateDefaults = @json($templateDefaults);
    const templateSelect = document.getElementById('template_id');
    const intro = document.getElementById('intro_text');
    const closing = document.getElementById('closing_text');
    const resetIntroBtn = document.getElementById('reset-intro-btn');
    const resetClosingBtn = document.getElementById('reset-closing-btn');

    if (resetIntroBtn) {
        resetIntroBtn.addEventListener('click', () => {
            if (!templateSelect.value) return;
            const defs = templateDefaults[templateSelect.value] ?? {};
            intro.value = defs.intro_text ?? '';
        });
    }

    if (resetClosingBtn) {
        resetClosingBtn.addEventListener('click', () => {
            if (!templateSelect.value) return;
            const defs = templateDefaults[templateSelect.value] ?? {};
            closing.value = defs.closing_text ?? '';
        });
    }

    templateSelect.addEventListener('change', () => {
        const defaults = templates[templateSelect.value]?.defaults ?? {};
        intro.value = defaults.intro_text ?? '';
        closing.value = defaults.closing_text ?? '';
        const editor = window.tinymce?.get('content_html');
        const termsEditor = window.tinymce?.get('terms_html');
        if (editor) {
            editor.setContent('');
            editor.save();
        } else {
            document.getElementById('content_html').value = '';
        }

        const terms = defaults.terms ?? [];
        let termsContent = '';
        if (Array.isArray(terms) && terms.length > 0) {
            termsContent = '<ol>' + terms.map(t => '<li>' + String(t).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[c])) + '</li>').join('') + '</ol>';
        }
        if (termsEditor) {
            termsEditor.setContent(termsContent);
            termsEditor.save();
        } else {
            document.getElementById('terms_html').value = termsContent;
        }
    });

    const currentUserId = {{ auth()->id() }};
    const senderSelect = document.getElementById('sender_id');
    const senderNameInput = document.getElementById('sender_name');
    const senderNotice = document.getElementById('sender-notice');

    function updateSenderNotice() {
        if (!senderSelect) return;
        const selectedOption = senderSelect.options[senderSelect.selectedIndex];
        const selectedId = parseInt(senderSelect.value, 10);
        if (selectedOption && senderNameInput) {
            senderNameInput.value = selectedOption.dataset.name || '';
        }
        if (senderNotice) {
            if (selectedId === currentUserId) {
                senderNotice.className = 'form-hint text-success mt-1';
                senderNotice.innerHTML = '<span class="badge bg-success-lt me-1">Otomatis</span> Pengirim adalah diri sendiri. Stamp perusahaan dan tanda tangan Anda otomatis terisi.';
            } else {
                senderNotice.className = 'form-hint text-warning mt-1';
                senderNotice.innerHTML = '<span class="badge bg-warning-lt me-1">Perlu Approval</span> Pengirim berbeda dengan Anda. Dokumen memerlukan approval dari penandatangan sebelum diterbitkan.';
            }
        }
    }

    if (senderSelect) {
        senderSelect.addEventListener('change', () => {
            updateSenderNotice();
        });
        updateSenderNotice();
    }
})()
</script>
@endpush
