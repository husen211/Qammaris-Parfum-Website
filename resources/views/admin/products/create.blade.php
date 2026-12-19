@extends('layouts.admin')

@section('content')
<div class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8">
    <nav class="flex mb-6" aria-label="Breadcrumb">
        <ol class="inline-flex items-center space-x-1 md:space-x-3">
            <li class="inline-flex items-center">
                <a href="{{ route('admin.products.index') }}" class="text-sm text-gray-500 hover:text-black">Produk</a>
            </li>
            <li>
                <div class="flex items-center">
                    <svg class="w-4 h-4 text-gray-400" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M7.293 14.707a1 1 0 010-1.414L10.586 10 7.293 6.707a1 1 0 011.414-1.414l4 4a1 1 0 010 1.414l-4 4a1 1 0 01-1.414 0z" clip-rule="evenodd"></path></svg>
                    <span class="ml-1 text-sm font-medium text-gray-800 md:ml-2">Tambah produk</span>
                </div>
            </li>
        </ol>
    </nav>

    <div class="flex items-center justify-between mb-8">
        <div>
            <h1 class="text-2xl font-bold text-gray-900">Tambah Produk</h1>
            <p class="mt-1 text-sm text-gray-500">Simpan nama kerja sebagai draft, lalu lengkapi sebelum produk ditayangkan.</p>
        </div>
        <a href="{{ route('admin.products.index') }}" class="text-sm font-medium text-gray-500 hover:text-black transition-colors">
            &larr; Batal
        </a>
    </div>

    @if ($errors->any())
    <div class="bg-red-50 border border-red-200 p-4 mb-6 rounded-lg">
        <div class="flex">
            <div class="ml-3">
                <h3 class="text-sm font-medium text-red-800">Periksa kembali data produk</h3>
                <ul class="mt-2 list-disc list-inside text-sm text-red-700">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        </div>
    </div>
    @endif

    <form action="{{ route('admin.products.store') }}" method="POST" enctype="multipart/form-data" data-publish-check>
        @csrf
        
        <div class="grid grid-cols-1 lg:grid-cols-3 gap-8">
            <div class="lg:col-span-2 space-y-6">
                
                <div class="bg-white p-6 rounded-xl shadow-sm border border-gray-200">
                    <h3 class="text-lg font-bold text-gray-900 mb-5 pb-2 border-b border-gray-100">Informasi Dasar</h3>
                    
                    <div class="space-y-5">
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-1">Nama Produk <span class="text-red-500">*</span></label>
                            <input type="text" data-required-for-publish="nama" name="name" value="{{ old('name') }}" class="w-full border-gray-300 rounded-lg shadow-sm focus:ring-black focus:border-black sm:text-sm @error('name') border-red-500 focus:ring-red-500 focus:border-red-500 @enderror" placeholder="Afnan 9 PM" required @error('name') aria-describedby="name-error" aria-invalid="true" @enderror>
                            @error('name')
                            <p id="name-error" class="mt-1 text-xs text-red-600">{{ $message }}</p>
                            @enderror
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-5">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Brand <span class="text-xs font-normal text-gray-400">Wajib saat publish</span></label>
                                <select data-required-for-publish="brand" name="brand_id" class="w-full border-gray-300 rounded-lg shadow-sm focus:ring-black focus:border-black sm:text-sm @error('brand_id') border-red-500 focus:ring-red-500 focus:border-red-500 @enderror" @error('brand_id') aria-describedby="brand-error" aria-invalid="true" @enderror>
                                    <option value="">Pilih brand</option>
                                    @foreach($brands as $brand)
                                    <option value="{{ $brand->id }}" {{ old('brand_id') == $brand->id ? 'selected' : '' }}>{{ $brand->name }}</option>
                                    @endforeach
                                </select>
                                @error('brand_id')
                                <p id="brand-error" class="mt-1 text-xs text-red-600">{{ $message }}</p>
                                @enderror
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Kategori <span class="text-xs font-normal text-gray-400">Wajib saat publish</span></label>
                                <select data-required-for-publish="kategori" name="category_id" class="w-full border-gray-300 rounded-lg shadow-sm focus:ring-black focus:border-black sm:text-sm @error('category_id') border-red-500 focus:ring-red-500 focus:border-red-500 @enderror" @error('category_id') aria-describedby="category-error" aria-invalid="true" @enderror>
                                    <option value="">Pilih kategori</option>
                                    @foreach($categories as $category)
                                    <option value="{{ $category->id }}" {{ old('category_id') == $category->id ? 'selected' : '' }}>{{ $category->name }}</option>
                                    @endforeach
                                </select>
                                @error('category_id')
                                <p id="category-error" class="mt-1 text-xs text-red-600">{{ $message }}</p>
                                @enderror
                            </div>
                        </div>

                        <div data-text-paste>
                            <label class="block text-sm font-medium text-gray-700 mb-1">Deskripsi <span class="text-xs font-normal text-gray-400">Wajib saat publish</span></label>
                            <textarea data-required-for-publish="deskripsi" name="description" rows="5" class="w-full border-gray-300 rounded-lg shadow-sm focus:ring-black focus:border-black sm:text-sm @error('description') border-red-500 focus:ring-red-500 focus:border-red-500 @enderror" placeholder="Profil aroma dan informasi penting produk." @error('description') aria-describedby="description-error" aria-invalid="true" @enderror>{{ old('description') }}</textarea>
                            @error('description')
                            <p id="description-error" class="mt-1 text-xs text-red-600">{{ $message }}</p>
                            @enderror
                            @include('admin.products._text_paste_panel')
                        </div>

                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-1">Compare At Price (Rp) <span class="text-gray-400 text-xs">(Optional)</span></label>
                            <input type="text" inputmode="numeric" data-rupiah-input data-compare-input name="compare_at_price" value="{{ old('compare_at_price') }}" min="1" step="1" class="w-full border-gray-300 rounded-lg shadow-sm focus:ring-black focus:border-black sm:text-sm @error('compare_at_price') border-red-500 focus:ring-red-500 focus:border-red-500 @enderror" placeholder="750000" @error('compare_at_price') aria-describedby="compare-at-price-error" aria-invalid="true" @enderror>
                            @include('admin.products._compare_price_options')
                            @error('compare_at_price')
                            <p id="compare-at-price-error" class="mt-1 text-xs text-red-600">{{ $message }}</p>
                            @enderror
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-5 items-end">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Gender <span class="text-xs font-normal text-gray-400">Wajib saat publish</span></label>
                                <select data-required-for-publish="gender" name="gender" class="w-full border-gray-300 rounded-lg shadow-sm focus:ring-black focus:border-black sm:text-sm">
                                    <option value="">Pilih gender</option>
                                    <option value="Unisex" {{ old('gender') == 'Unisex' ? 'selected' : '' }}>Unisex</option>
                                    <option value="Pria" {{ old('gender') == 'Pria' ? 'selected' : '' }}>Pria</option>
                                    <option value="Wanita" {{ old('gender') == 'Wanita' ? 'selected' : '' }}>Wanita</option>
                                </select>
                            </div>
                            <div class="pb-3">
                                <label class="inline-flex items-center cursor-pointer">
                                    <input type="checkbox" name="is_best_seller" value="1" class="rounded border-gray-300 text-black shadow-sm focus:border-black focus:ring focus:ring-black focus:ring-opacity-50" {{ old('is_best_seller') ? 'checked' : '' }}>
                                    <span class="ml-2 text-sm text-gray-700">Tandai sebagai Terlaris</span>
                                </label>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="bg-white p-6 rounded-xl shadow-sm border border-gray-200">
                    <h3 class="text-lg font-bold text-gray-900 mb-5 pb-2 border-b border-gray-100">Fragrance Notes</h3>
                    
                    <div class="space-y-4">
                        <div>
                            <label class="block text-xs font-bold uppercase tracking-wider text-gray-500 mb-1">Top Notes</label>
                            <input type="text" name="top_notes" value="{{ old('top_notes') }}" class="w-full border-gray-300 rounded-lg shadow-sm focus:ring-black focus:border-black sm:text-sm" placeholder="Citrus, Bergamot, Apple">
                            <p class="mt-1 text-xs text-gray-400">Use commas to separate notes.</p>
                        </div>
                        <div>
                            <label class="block text-xs font-bold uppercase tracking-wider text-gray-500 mb-1">Middle Notes (Heart)</label>
                            <input type="text" name="middle_notes" value="{{ old('middle_notes') }}" class="w-full border-gray-300 rounded-lg shadow-sm focus:ring-black focus:border-black sm:text-sm" placeholder="Rose, Jasmine, Saffron">
                        </div>
                        <div>
                            <label class="block text-xs font-bold uppercase tracking-wider text-gray-500 mb-1">Base Notes</label>
                            <input type="text" name="base_notes" value="{{ old('base_notes') }}" class="w-full border-gray-300 rounded-lg shadow-sm focus:ring-black focus:border-black sm:text-sm" placeholder="Vanilla, Musk, Oud, Amber">
                        </div>
                    </div>
                </div>

                <div class="bg-white p-6 rounded-xl shadow-sm border border-gray-200">
                    <div class="mb-5 pb-2 border-b border-gray-100">
                        <h3 class="text-lg font-bold text-gray-900">Ukuran & Harga</h3>
                        <p class="text-xs text-gray-500 mt-1">Opsional untuk draft; satu ukuran dan harga wajib sebelum publish.</p>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 bg-gray-50 p-4 rounded-lg border border-gray-200">
                        <div>
                            <label for="offer-volume" class="block text-xs font-medium text-gray-600 mb-1">Ukuran (ml) <span class="text-gray-400">Wajib saat publish</span></label>
                            <input id="offer-volume" type="number" data-required-for-publish="ukuran (ml)" name="variants[0][volume]" value="{{ old('variants.0.volume') }}" min="1" step="1" class="w-full border-gray-300 rounded shadow-sm text-sm focus:ring-black focus:border-black @error('variants.0.volume') border-red-500 @enderror" placeholder="100">
                            @error('variants.0.volume')
                            <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                            @enderror
                        </div>
                        <div>
                            <label for="offer-price" class="block text-xs font-medium text-gray-600 mb-1">Harga Jual (Rp) <span class="text-gray-400">Wajib saat publish</span></label>
                            <input id="offer-price" type="text" inputmode="numeric" data-rupiah-input data-required-for-publish="harga jual" name="variants[0][price]" value="{{ old('variants.0.price') }}" min="1" step="1" class="w-full border-gray-300 rounded shadow-sm text-sm focus:ring-black focus:border-black @error('variants.0.price') border-red-500 @enderror" placeholder="500000">
                            @error('variants.0.price')
                            <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                            @enderror
                        </div>
                        <div>
                            <label for="offer-stock" class="block text-xs font-medium text-gray-600 mb-1">Snapshot Stok <span class="text-gray-400">Opsional</span></label>
                            <input id="offer-stock" type="number" name="variants[0][stock]" value="{{ old('variants.0.stock', 0) }}" min="0" step="1" class="w-full border-gray-300 rounded shadow-sm text-sm focus:ring-black focus:border-black @error('variants.0.stock') border-red-500 @enderror">
                            <p class="mt-1 text-xs text-gray-400">Bukan jaminan stok live.</p>
                            @error('variants.0.stock')
                            <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                            @enderror
                        </div>
                        @include('admin.products._size_options')
                    </div>
                </div>
            </div>

            <div class="space-y-6">
                <div class="bg-white p-6 rounded-xl shadow-sm border border-gray-200">
                    <h3 class="text-lg font-bold text-gray-900 mb-4 pb-2 border-b border-gray-100">Foto Produk</h3>
                    
                    <p class="mb-3 text-xs text-gray-500">Wajib saat publish. Foto pertama otomatis menjadi cover katalog; urutan dapat diubah setelah draft disimpan.</p>
                    @include('admin.products._photo_picker', ['inputId' => 'images', 'inputName' => 'images[]', 'errorKey' => 'images', 'slots' => \App\Models\ProductImage::MAX_PER_PRODUCT, 'existing' => 0])
                </div>

                <div class="bg-white p-6 rounded-xl shadow-sm border border-gray-200">
                    <h3 class="text-base font-bold text-gray-900">Syarat publish</h3>
                    <p class="mt-1 text-xs leading-relaxed text-gray-500">Draft hanya membutuhkan nama kerja. Sebelum tayang, lengkapi:</p>
                    <ul class="mt-3 space-y-2 text-xs text-gray-600">
                        @foreach(['Brand dan kategori', 'Deskripsi dan gender', 'Satu ukuran dan harga valid', 'Satu foto utama'] as $requirement)
                            <li class="flex items-start gap-2">
                                <span class="mt-1 h-1.5 w-1.5 flex-none rounded-full bg-gray-400" aria-hidden="true"></span>
                                <span>{{ $requirement }}</span>
                            </li>
                        @endforeach
                    </ul>
                </div>

                <div class="sticky top-6 space-y-3">
                    <p data-publish-check-summary role="alert" hidden class="rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900"></p>
                    <button type="submit" name="publication_action" value="draft" class="w-full rounded-xl border border-gray-300 bg-white px-4 py-3 text-sm font-semibold text-gray-800 transition-colors hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-black focus:ring-offset-2">
                        Simpan sebagai draft
                    </button>
                    <button type="submit" name="publication_action" value="published" class="w-full rounded-xl bg-black px-4 py-3 text-sm font-bold uppercase tracking-widest text-white shadow-lg transition-colors hover:bg-gray-800 focus:outline-none focus:ring-2 focus:ring-black focus:ring-offset-2">
                        Publish produk
                    </button>
                    <p class="text-center text-xs leading-relaxed text-gray-500">Publish akan ditolak bila syarat katalog belum lengkap.</p>
                </div>
            </div>
        </div>
    </form>
</div>

@endsection
