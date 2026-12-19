@extends('layouts.admin')

@section('content')
{{-- UI-AUDIT-02: Indonesian, short labels only; no framework version or role claim on screen. --}}
@php($tile = 'flex min-h-24 flex-col justify-between rounded-lg border border-gray-200 bg-white p-4 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-black hover:border-gray-400')
@php($action = 'flex min-h-11 items-center justify-center rounded-lg border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-900 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-black hover:bg-gray-50')
<div class="space-y-6">
    <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
        <h1 class="text-2xl font-bold tracking-tight text-gray-900">Dashboard</h1>
        <p class="text-sm text-gray-600">{{ now()->timezone('Asia/Makassar')->locale('id')->translatedFormat('l, j F Y') }}</p>
    </div>

    <div class="grid grid-cols-3 gap-3 sm:gap-4">
        <a href="{{ route('admin.products.index') }}" class="{{ $tile }}">
            <span class="text-sm text-gray-600">Produk</span>
            <span class="text-2xl font-bold tabular-nums text-gray-900 sm:text-3xl">{{ number_format($productCount, 0, ',', '.') }}</span>
        </a>
        @can('catalog.manage')
            <a href="{{ route('admin.brands.index') }}" class="{{ $tile }}">
                <span class="text-sm text-gray-600">Brand</span>
                <span class="text-2xl font-bold tabular-nums text-gray-900 sm:text-3xl">{{ number_format($brandCount, 0, ',', '.') }}</span>
            </a>
            <a href="{{ route('admin.categories.index') }}" class="{{ $tile }}">
                <span class="text-sm text-gray-600">Kategori</span>
                <span class="text-2xl font-bold tabular-nums text-gray-900 sm:text-3xl">{{ number_format($categoryCount, 0, ',', '.') }}</span>
            </a>
        @else
            <div class="{{ $tile }}">
                <span class="text-sm text-gray-600">Brand</span>
                <span class="text-2xl font-bold tabular-nums text-gray-900 sm:text-3xl">{{ number_format($brandCount, 0, ',', '.') }}</span>
            </div>
            <div class="{{ $tile }}">
                <span class="text-sm text-gray-600">Kategori</span>
                <span class="text-2xl font-bold tabular-nums text-gray-900 sm:text-3xl">{{ number_format($categoryCount, 0, ',', '.') }}</span>
            </div>
        @endcan
    </div>

    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
        @can('catalog.manage')
            <a href="{{ route('admin.products.create') }}" class="{{ $action }}">Tambah produk</a>
        @endcan
        @can('orders.manage')
            <a href="{{ route('admin.orders.index') }}" class="{{ $action }}">Pesanan</a>
        @endcan
        @can('catalog.manage')
            <a href="{{ route('admin.fragrance.index') }}" class="{{ $action }}">Tes preferensi parfum</a>
        @endcan
        <a href="{{ route('home') }}" target="_blank" rel="noopener" class="{{ $action }}">Lihat website</a>
    </div>
</div>
@endsection
