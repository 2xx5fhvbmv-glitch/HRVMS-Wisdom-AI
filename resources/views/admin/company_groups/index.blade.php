@extends('admin.layouts.app')
@section('page_tab_title', 'Groups')

@section('content')
<div class="content-wrapper">
  <section class="content">
    <div class="container-fluid">
      @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
      @if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif

      <div class="card">
        <div class="card-header"><h1 class="mb-0">Groups</h1></div>
        <div class="card-body">
          <p class="text-muted">A group owns several organizations. Each employee is still paid by one organization; its HR can charge part
            of the employee's cost to another organization of the same group (Payroll › Cost Sharing).</p>
          <table class="table table-sm">
            <thead><tr><th>Name</th><th>Organizations</th><th></th></tr></thead>
            <tbody>
              @foreach($groups as $g)
                <tr>
                    <td><input form="grp-{{ $g->id }}" name="name" class="form-control form-control-sm" value="{{ $g->name }}" maxlength="120" required aria-label="Group name"></td>
                    <td>{{ $g->orgs ? implode(', ', $g->orgs) : '—' }}</td>
                    <td><form id="grp-{{ $g->id }}" method="POST" action="{{ route('admin.company_groups.save', $g->id) }}">@csrf<button class="btn btn-sm btn-primary">Save</button></form></td>
                </tr>
              @endforeach
              <tr>
                  <td><input form="grp-new" name="name" class="form-control form-control-sm" placeholder="New group" maxlength="120" required aria-label="New group name"></td>
                  <td></td>
                  <td><form id="grp-new" method="POST" action="{{ route('admin.company_groups.save') }}">@csrf<button class="btn btn-sm btn-success">Add</button></form></td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>

      <div class="card">
        <div class="card-header"><h2 class="mb-0 h4">Organizations</h2></div>
        <div class="card-body">
          <p class="text-muted">Taking an organization out of a group removes its cost splits with the other organizations of that group.</p>
          <table class="table table-sm">
            <thead><tr><th>Organization</th><th>Group</th><th></th></tr></thead>
            <tbody>
              @foreach($orgs as $o)
                <tr>
                    <td>{{ $o->resort_name }}</td>
                    <td>
                      <select form="org-{{ $o->id }}" name="company_group_id" class="form-control form-control-sm" aria-label="Group for {{ $o->resort_name }}">
                        <option value="">No group</option>
                        @foreach($groups as $g)<option value="{{ $g->id }}" @selected($o->company_group_id == $g->id)>{{ $g->name }}</option>@endforeach
                      </select>
                    </td>
                    <td><form id="org-{{ $o->id }}" method="POST" action="{{ route('admin.company_groups.assign') }}">@csrf<input type="hidden" name="resort_id" value="{{ $o->id }}"><button class="btn btn-sm btn-primary">Save</button></form></td>
                </tr>
              @endforeach
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </section>
</div>
@endsection
