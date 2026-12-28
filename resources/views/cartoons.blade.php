@extends('layouts.app')
@section('title', 'Cartoon Studio · DreamCover')
@section('styles')
<link rel="stylesheet" href="{{ asset('css/cartoons.css') }}?v={{ filemtime(public_path('css/cartoons.css')) }}">
@endsection
@section('content')
<div id="toon">
    <div class="ct-top">
        <span class="ct-mark" aria-hidden="true">✦</span><strong>Cartoon Studio</strong>
        <span class="ct-muted" id="ct-worker">Local Studio</span>
        <div class="ct-tools">
            @if($episode)
            <span role="status" id="ct-saved">Saved</span>
            <button data-do="save">Save</button>
            <button data-do="tab" data-id="Watch">▷ Preview</button>
            <button class="primary" data-do="film">↓ Download film</button>
            @endif
        </div>
    </div>
    <div class="ct-shell">
        <aside>
            <p class="eyebrow">Episodes · {{ $episodes->count() }}</p>
            @foreach($episodes as $item)
                <a href="{{ route('cartoon.show',$item->id) }}" @class(['current'=>$episode?->id===$item->id])>
                    <small>{{ str_pad($episodes->count()-$loop->index,2,'0',STR_PAD_LEFT) }}</small>{{ $item->title }}
                </a>
            @endforeach
            <button data-do="new">＋ New episode</button>
            <div id="ct-contents"></div>
        </aside>
        <div class="ct-main">
            @if($episode)
                <div class="ct-line"><span class="eyebrow">Episode {{ str_pad($episodes->reverse()->values()->search(fn($e)=>$e->id===$episode->id)+1,2,'0',STR_PAD_LEFT) }}</span><span id="ct-time"></span></div>
                <h1 id="ct-title">{{ $episode->title }}</h1>
                <nav id="ct-nav" aria-label="Episode tools"></nav>
                <div id="ct-alert" role="alert" hidden></div>
                <div id="ct-panel"></div>
            @else
                <p class="eyebrow">Your first production</p>
                <h1>Make a cartoon</h1>
                <p>Start with a story, create the cast and turn each scene into a short film.</p>
                <button class="primary" data-do="new">＋ Create episode</button>
            @endif
        </div>
    </div>
    <dialog id="ct-new"><form action="{{ route('cartoon.index') }}" method="POST">@csrf
        <h2>New episode</h2>
        <label>Episode title<input name="title" required maxlength="120" autofocus></label>
        <div class="ct-row"><button type="button" data-do="close">Cancel</button><button class="primary">Create episode</button></div>
    </form></dialog>
    <dialog id="ct-large"><img alt="Scene artwork"><button data-do="close">Close</button></dialog>
</div>
@endsection
@section('scripts')
<script>
window.cartoonState = {{ Illuminate\Support\Js::from(['episode'=>$episode,'voices'=>$voices,'base'=>route('cartoon.index')]) }};
</script>
<script src="{{ asset('js/cartoons.js') }}?v={{ filemtime(public_path('js/cartoons.js')) }}"></script>
@endsection
