<div id="deleteAccountSection" class="card">
    <div class="card-header">
        <h2 class="card-title h4">@lang('Permanently delete account')</h2>
    </div>
    <div class="card-body">
        <p class="card-text">
            @lang('This permanently removes the user, their account records, support tickets, and uploaded profile and ticket files. This action cannot be undone.')
        </p>
        <button type="button" class="btn btn-danger" data-bs-toggle="modal" data-bs-target="#deleteModal">
            @lang('Delete account and data')
        </button>
    </div>
</div>

<div class="modal fade" id="deleteModal" tabindex="-1" role="dialog" aria-labelledby="deleteModalLabel" data-bs-backdrop="static" aria-hidden="true">
    <div class="modal-dialog" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h3 class="modal-title" id="deleteModalLabel">
                    <i class="fa-light fa-square-check"></i> @lang('Confirm permanent deletion')
                </h3>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="@lang('Close')"></button>
            </div>
            <form action="{{ route('admin.user.delete', $user->id) }}" method="post">
                @csrf
                @method('delete')
                <div class="modal-body">
                    <p>{{ __('Delete :email and all account data? This cannot be undone.', ['email' => $user->email]) }}</p>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="confirm_delete" value="1" id="confirmDeleteUser" required>
                        <label class="form-check-label" for="confirmDeleteUser">
                            @lang('I understand. Permanently delete this account.')
                        </label>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-white" data-bs-dismiss="modal">@lang('Cancel')</button>
                    <button type="submit" class="btn btn-danger">@lang('Delete permanently')</button>
                </div>
            </form>
        </div>
    </div>
</div>
