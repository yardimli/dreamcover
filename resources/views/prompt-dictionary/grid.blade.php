@extends('layouts.app')

@section('content')
	<div class="container py-4" style="padding-bottom: 100px;">
		<div class="flex flex-wrap items-center justify-between gap-4 mb-6">
			<div>
				<h1 class="text-3xl font-bold tracking-tight">Prompt Dictionary</h1>
				<p class="text-muted">A visual grid of your reusable prompt components.</p>
			</div>
			<div class="flex flex-wrap gap-2">
				<button type="button" class="btn btn-outline-secondary" data-ui-toggle="modal" data-ui-target="#generateEntriesModal">Auto-Generate Entries</button>
				<a href="{{ route('prompt-dictionary.edit') }}" class="btn btn-primary">Add New Entry</a>
			</div>
		</div>

		@if(session('success'))
			<div class="alert alert-success">
				{{ session('success') }}
			</div>
		@endif
		@if(session('error'))
			<div class="alert alert-danger">
				{{ session('error') }}
			</div>
		@endif

		<div class="mb-4">
			<form action="{{ route('prompt-dictionary.index') }}" method="GET" id="filter-form" class="flex flex-wrap items-center gap-3">
				<div>
					<label for="category-filter" class="text-sm font-semibold">Filter by Category:</label>
				</div>
				<div>
					<select name="category" id="category-filter" class="form-select">
						<option value="">All Categories</option>
						@foreach($wordCategories as $cat)
							<option value="{{ $cat }}" {{ $category == $cat ? 'selected' : '' }}>{{ $cat }}</option>
						@endforeach
					</select>
				</div>
			</form>
		</div>


		@if($entries->isEmpty())
			<div class="text-center p-5 border rounded">
				<h4>{{ $category ? 'No entries in this category.' : 'Your dictionary is empty.' }}</h4>
				<p>Add an entry manually or use the AI generator to get started.</p>
			</div>
		@else
			<div class="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-6">
				@foreach($entries as $entry)
					<div class="min-w-0">
						<a href="{{ route('prompt-dictionary.edit', ['entry_id' => $entry->id]) }}" class="card block h-full transition hover:-translate-y-1 hover:shadow-lg focus-visible:ring-2 focus-visible:ring-dream-500">
							<img src="{{ $entry->image_path ? \App\Support\ImageUrl::preview($entry->image_path) : asset('dictionary-placeholder.svg') }}" class="block aspect-square w-full object-cover" alt="{{ $entry->name }}">
							<div class="p-3 [overflow-wrap:anywhere]">
								<p class="text-center text-sm font-semibold mb-1">{{ $entry->name }}</p>

								@if($entry->word_category)
									<p class="text-center mb-0"><span class="text-xs text-dream-700 dark:text-dream-100">{{ $entry->word_category }}</span></p>
								@endif

							</div>
						</a>
					</div>
				@endforeach
			</div>
		@endif
	</div>

	{{-- Auto-Generate Entries Modal --}}
	<div class="modal fade" id="generateEntriesModal" tabindex="-1" aria-labelledby="generateEntriesModalLabel" aria-hidden="true">
		<div class="modal-dialog modal-xl">
			<div class="modal-content">
				<div class="modal-header">
					<h5 class="modal-title" id="generateEntriesModalLabel">Auto-Generate Dictionary Entries with AI</h5>
					<button type="button" class="btn-close" data-ui-dismiss="modal" aria-label="Close"></button>
				</div>
				<div class="modal-body">
					<div class="row">
						<div class="col-md-5">
							<div class="mb-3">
								<label for="generate-entries-prompt" class="form-label">Instructions for AI</label>
								<textarea class="form-control" id="generate-entries-prompt" rows="8">Create a punk music dictionary with descriptions that are suitable for use in image generation. Each description should only include descriptive words an image generator would understand, focusing on visual style, clothing, and mood.</textarea>
							</div>

							<div class="mb-3">
								<label for="generate-entries-category" class="form-label">Category (Optional)</label>
								<input class="form-control" list="generate-word-categories-list" id="generate-entries-category" placeholder="Assign a category to all generated entries">
								<datalist id="generate-word-categories-list">
									@foreach($wordCategories as $category)
										<option value="{{ $category }}">
									@endforeach
								</datalist>
							</div>

							<div class="mb-3">
								<label for="generate-entries-count" class="form-label">Number of Entries</label>
								<select id="generate-entries-count" class="form-select">
									@for ($i = 1; $i <= 20; $i++)
										<option value="{{ $i }}" {{ $i == 10 ? 'selected' : '' }}>{{ $i }}</option>
									@endfor
								</select>
							</div>
							<div class="mb-3">
								<label for="generate-entries-model" class="form-label">AI Model</label>
								<select class="form-select" id="generate-entries-model">
									@if(empty($models))
										<option value="" disabled>Could not load models.</option>
									@else
										@foreach($models as $model)
											<option value="{{ $model['id'] }}">{{ $model['name'] }}</option>
										@endforeach
									@endif
								</select>
							</div>
							<div class="mb-3 d-none">
								<label for="generate-entries-full-prompt" class="form-label">Full Prompt Sent to AI</label>
								<textarea class="form-control" id="generate-entries-full-prompt" rows="10"></textarea>
							</div>

							<button type="button" class="btn btn-primary" id="generate-entries-create-btn">
								<span class="spinner-border spinner-border-sm d-none" role="status" aria-hidden="true"></span>
								Generate Preview
							</button>

						</div>
						<div class="col-md-7">
							<h6>Generated Preview</h6>
							<div id="generate-entries-preview-area" class="border p-3 rounded" style="max-height: 500px; overflow-y: auto;">

								<p class="text-muted">Click "Generate Preview" to create new entries and see a preview here.</p>

							</div>
						</div>
					</div>
				</div>
				<div class="modal-footer">
					<button type="button" class="btn btn-secondary" data-ui-dismiss="modal">Cancel</button>

					<button type="button" class="btn btn-success d-none" id="add-generated-entries-btn">Save Entries & Refresh</button>

				</div>
			</div>
		</div>
	</div>
@endsection

@section('scripts')

	<script src="{{ asset('js/prompt-dictionary-grid.js') }}?v={{ filemtime(public_path('js/prompt-dictionary-grid.js')) }}"></script>

@endsection
