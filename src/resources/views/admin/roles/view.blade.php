@extends('layouts.admin')

@section('title')
    Roles: {{ $role->name }}
@endsection

@section('content-header')
    <h1>{{ $role->name }}<small>Rank {{ $role->rank }} &middot; {{ $role->users_count }} {{ \Illuminate\Support\Str::plural('member', $role->users_count) }}</small></h1>
    <ol class="breadcrumb">
        <li><a href="{{ route('admin.index') }}">Admin</a></li>
        <li><a href="{{ route('admin.roles') }}">Roles</a></li>
        <li class="active">{{ $role->name }}</li>
    </ol>
@endsection

@section('content')
<style>
    .roles-groups { column-count: 2; column-gap: 15px; }
    .roles-groups .box { break-inside: avoid; display: inline-block; width: 100%; }
    @media (max-width: 991px) { .roles-groups { column-count: 1; } }
    .roles-perm { display: block; font-weight: normal; padding: 4px 0; margin: 0; cursor: pointer; }
    .roles-perm input { margin-right: 8px; }
    .roles-perm code { font-size: 11px; margin-left: 4px; }
    .roles-toolbar .form-control { max-width: 320px; display: inline-block; }
    .roles-save { position: sticky; bottom: 0; z-index: 5; }
</style>
<form action="{{ route('admin.roles.update', $role->id) }}" method="POST" id="roleForm">
    {!! csrf_field() !!}
    {!! method_field('PATCH') !!}
    <div class="box box-primary">
        <div class="box-body">
            <div class="row">
                <div class="col-sm-6 form-group">
                    <label for="roleName" class="control-label">Name</label>
                    <input type="text" id="roleName" name="name" class="form-control" maxlength="64" value="{{ old('name', $role->name) }}" required>
                    <p class="help-block">Shown on the Roles page and to staff. Renaming keeps every member and permission.</p>
                </div>
                <div class="col-sm-6 form-group roles-toolbar">
                    <label for="permFilter" class="control-label">Permissions <span class="text-muted" id="permCount"></span></label>
                    <div>
                        <input type="search" id="permFilter" class="form-control" placeholder="Filter, e.g. delete or nodes">
                        <button type="button" class="btn btn-default" data-all="1">Select all</button>
                        <button type="button" class="btn btn-default" data-all="0">Clear</button>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="roles-groups">
        @foreach ($groups as $group => $permissions)
            <div class="box box-default roles-group">
                <div class="box-header with-border">
                    <label class="roles-perm" style="padding: 0;">
                        <input type="checkbox" class="roles-group-toggle">
                        <strong>{{ $group }}</strong>
                        <span class="badge pull-right roles-group-count"></span>
                    </label>
                </div>
                <div class="box-body">
                    @foreach ($permissions as $key => $label)
                        <label class="roles-perm" data-search="{{ strtolower($group . ' ' . $key . ' ' . $label) }}">
                            <input type="checkbox" name="permissions[]" value="{{ $key }}" @checked(in_array($key, old('permissions', $role->permissions), true))>
                            {{ $label }}<code>{{ $key }}</code>
                        </label>
                    @endforeach
                </div>
            </div>
        @endforeach
    </div>

    <div class="box roles-save">
        <div class="box-footer">
            <a href="{{ route('admin.roles') }}" class="btn btn-default">Back to roles</a>
            <button type="submit" class="btn btn-primary pull-right">Save {{ $role->name }}</button>
        </div>
    </div>
</form>
@endsection

@section('footer-scripts')
    @parent
    <script>
        (function () {
            var form = $('#roleForm');
            var boxes = form.find('input[name="permissions[]"]');

            function refresh() {
                form.find('.roles-group').each(function () {
                    var own = $(this).find('input[name="permissions[]"]');
                    var on = own.filter(':checked').length;
                    var toggle = $(this).find('.roles-group-toggle')[0];
                    toggle.checked = on === own.length;
                    toggle.indeterminate = on > 0 && on < own.length;
                    $(this).find('.roles-group-count').text(on + '/' + own.length);
                });
                $('#permCount').text('(' + boxes.filter(':checked').length + ' of ' + boxes.length + ')');
            }

            form.on('change', 'input[name="permissions[]"]', refresh);
            form.on('change', '.roles-group-toggle', function () {
                $(this).closest('.roles-group').find('input[name="permissions[]"]:visible').prop('checked', this.checked);
                refresh();
            });
            form.find('[data-all]').on('click', function () {
                boxes.filter(':visible').prop('checked', $(this).data('all') === 1);
                refresh();
            });
            $('#permFilter').on('input', function () {
                var q = this.value.trim().toLowerCase();
                form.find('.roles-group').each(function () {
                    var hits = $(this).find('.roles-perm[data-search]').each(function () {
                        $(this).toggle(!q || $(this).data('search').indexOf(q) !== -1);
                    }).filter(':visible').length;
                    $(this).toggle(hits > 0);
                });
            });
            refresh();
        })();
    </script>
@endsection
