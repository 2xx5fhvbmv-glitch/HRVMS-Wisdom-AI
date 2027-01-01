@extends('admin.layouts.app')
@section('page_tab_title', 'Industries')

@section('content')
<div class="content-wrapper">
  <section class="content">
    <div class="container-fluid">
      @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
      @if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif

      <div class="card">
        <div class="card-header"><h1 class="mb-0">Industries</h1></div>
        <div class="card-body">
          <p class="text-muted">The industries a client can be given. The starter pack is only <strong>suggested</strong> on the client's permissions page —
            choosing an industry never changes the client's settings by itself.</p>
          <table class="table table-sm">
            <thead><tr><th>Name</th><th>Suggested starter pack</th><th>Active</th><th>Clients</th><th></th></tr></thead>
            <tbody>
              @foreach($industries as $i)
                <tr>
                    <td><input form="ind-{{ $i->id }}" name="name" class="form-control form-control-sm" value="{{ $i->name }}" maxlength="120" required aria-label="Industry name"></td>
                    <td>
                      <select form="ind-{{ $i->id }}" name="starter_pack" class="form-control form-control-sm" aria-label="Suggested starter pack">
                        <option value="">None</option>
                        @foreach($packs as $key => $label)<option value="{{ $key }}" @selected($i->starter_pack === $key)>{{ $label }}</option>@endforeach
                      </select>
                    </td>
                    <td><input form="ind-{{ $i->id }}" type="hidden" name="is_active" value="0"><input form="ind-{{ $i->id }}" type="checkbox" name="is_active" value="1" @checked($i->is_active) aria-label="Active"></td>
                    <td>{{ $i->clients }}</td>
                    <td><form id="ind-{{ $i->id }}" method="POST" action="{{ route('admin.industries.save', $i->id) }}">@csrf<button class="btn btn-sm btn-primary">Save</button></form></td>
                </tr>
              @endforeach
              <tr>
                  <td><input form="ind-new" name="name" class="form-control form-control-sm" placeholder="New industry" maxlength="120" required aria-label="New industry name"></td>
                  <td>
                    <select form="ind-new" name="starter_pack" class="form-control form-control-sm" aria-label="Suggested starter pack">
                      <option value="">None</option>
                      @foreach($packs as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                    </select>
                  </td>
                  <td>—</td>
                  <td></td>
                  <td><form id="ind-new" method="POST" action="{{ route('admin.industries.save') }}">@csrf<input type="hidden" name="is_active" value="1"><button class="btn btn-sm btn-success">Add</button></form></td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </section>
</div>
@endsection
