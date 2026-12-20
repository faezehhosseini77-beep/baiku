@extends('errors.shell')

@section('title', 'در حال به‌روزرسانی')
@section('code', '503')
@section('heading', 'فروشگاه در حال به‌روزرسانی است')

@section('body')
    <p>چند دقیقهٔ دیگر دوباره سر بزنید. سبد خرید شما در همین مرورگر می‌ماند.</p>
@endsection

@section('actions')
    <a class="btn btn-primary" href="/">تلاش دوباره</a>
@endsection
