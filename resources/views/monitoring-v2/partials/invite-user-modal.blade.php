{{-- Приглашение в проект: по email или из команд профиля --}}
<div class="modal fade" id="cabinetMonV2InviteModal" tabindex="-1" role="dialog" aria-labelledby="cabinetMonV2InviteModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
        <div class="modal-content">
            <div class="modal-header border-0 pb-0">
                <h5 class="modal-title" id="cabinetMonV2InviteModalLabel">{{ __('Add user to project') }}</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
            </div>
            <div class="modal-body pt-3">
                <input type="hidden" id="cabinetMonV2InviteProjectId" value="">

                <div class="btn-group cabinet-mon-v2-invite-mode w-100 mb-3" role="group" aria-label="{{ __('Monitoring invite mode') }}">
                    <input type="radio" class="btn-check" name="cabinet_mon_invite_mode" id="cabinetMonInviteModeEmail" value="email" autocomplete="off" checked>
                    <label class="btn btn-outline-secondary" for="cabinetMonInviteModeEmail">{{ __('Monitoring invite by email') }}</label>
                    <input type="radio" class="btn-check" name="cabinet_mon_invite_mode" id="cabinetMonInviteModeTeam" value="team" autocomplete="off">
                    <label class="btn btn-outline-secondary" for="cabinetMonInviteModeTeam">{{ __('Monitoring invite from team') }}</label>
                </div>

                <div data-mon-invite-pane="email">
                    <label class="form-label" for="cabinetMonV2InviteEmail">{{ __('Email user') }}</label>
                    <input type="text"
                           class="form-control"
                           id="cabinetMonV2InviteEmail"
                           name="email"
                           placeholder="test@mail.ru, test2@mail.ru"
                           autocomplete="off">
                    <p class="form-text small text-secondary mb-0 mt-1">{{ __('Monitoring invite email hint') }}</p>
                </div>

                <div data-mon-invite-pane="team" class="d-none">
                    <div class="mb-3">
                        <label class="form-label" for="cabinetMonV2InviteTeams">{{ __('Monitoring invite whole team label') }}</label>
                        <select id="cabinetMonV2InviteTeams"
                                class="form-select"
                                name="team_ids[]"
                                multiple
                                data-placeholder="{{ __('Monitoring invite whole team placeholder') }}">
                        </select>
                        <p class="form-text small text-secondary mb-0 mt-1">{{ __('Monitoring invite whole team hint') }}</p>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="cabinetMonV2InvitePeople">{{ __('Monitoring invite people label') }}</label>
                        <select id="cabinetMonV2InvitePeople"
                                class="form-select"
                                name="user_ids[]"
                                multiple
                                data-placeholder="{{ __('Monitoring invite people placeholder') }}">
                        </select>
                        <p class="form-text small text-secondary mb-0 mt-1" data-mon-invite-team-hint>
                            {{ __('Monitoring invite team hint') }}
                            <a href="{{ route('profile.index') }}#team">{{ __('My team') }}</a>
                        </p>
                        <p class="form-text small text-warning mb-0 mt-1 d-none" data-mon-invite-team-empty>
                            {{ __('Monitoring invite team empty') }}
                            <a href="{{ route('profile.index') }}#team">{{ __('My team') }}</a>
                        </p>
                    </div>

                    <div data-mon-invite-roster-wrap class="d-none">
                        <div class="d-flex align-items-center justify-content-between gap-2 mb-2">
                            <label class="form-label mb-0">{{ __('Monitoring invite roster label') }}</label>
                            <div class="cabinet-mon-v2-invite-roster-bulk d-flex align-items-center gap-2">
                                <span class="small text-secondary text-nowrap">{{ __('Monitoring invite roster bulk') }}</span>
                                <select id="cabinetMonV2InviteBulkStatus" class="form-select form-select-sm" aria-label="{{ __('Monitoring invite roster bulk') }}">
                                    {{-- роли подставляются при открытии --}}
                                </select>
                            </div>
                        </div>
                        <div id="cabinetMonV2InviteRoster" class="cabinet-mon-v2-invite-roster"></div>
                    </div>
                </div>

                <div class="mt-3" data-mon-invite-status-single>
                    <label class="form-label" for="cabinetMonV2InviteStatus">{{ __('User status') }}</label>
                    <select id="cabinetMonV2InviteStatus" class="form-select" name="status">
                        {{-- роли подставляются при открытии из /monitoring/get-user-status-options --}}
                    </select>
                </div>
            </div>
            <div class="modal-footer border-top">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">{{ __('Close') }}</button>
                <button type="button" class="btn btn-success" id="cabinetMonV2InviteSubmit">{{ __('Invite') }}</button>
            </div>
        </div>
    </div>
</div>
