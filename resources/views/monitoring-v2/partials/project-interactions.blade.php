<script>
    (function () {
        const $root = $('#cabinet-mon-v2-root');

        function refreshList() {
            if (window.cabinetMonV2List && typeof window.cabinetMonV2List.reload === 'function') {
                window.cabinetMonV2List.reload();
            } else {
                window.location.reload();
            }
        }

        toastr.options = {
            preventDuplicates: true,
            timeOut: '5000',
            maxOpened: 3,
            autoDismiss: true,
        };

        $('.modal').on('show.bs.modal', function (event) {
            const modal = $(this);
            const button = $(event.relatedTarget);
            const type = button.data('type');
            const projectId = button.data('id');

            if (type === 'create_keywords') {
                axios.get(`/monitoring/keywords/${projectId}/create`).then(function (response) {
                    const content = response.data;
                    modal.find('.modal-content').html(content);
                    modal.find('#upload-queries').click(function () {
                        const self = $(this);
                        const csv = self.closest('.input-group').find('#upload');

                        if (csv[0].files.length && csv[0].files[0].type === 'text/csv') {
                            csv.parse({
                                config: {
                                    skipEmptyLines: 'greedy',
                                    complete: function (result) {
                                        let value = '';
                                        $.each(result.data, function (i, item) {
                                            if (item[0]) {
                                                value += item[0] + '\r\n';
                                            }
                                        });
                                        modal.find('textarea[name="query"]').val(value);
                                    },
                                    download: 0,
                                },
                            });
                        } else {
                            toastr.error(@json(__('Upload csv file required')));
                        }
                    });
                }).then(function () {
                    const group = modal.find('.form-select[name="monitoring_group_id"]');
                    if (group.length) {
                        group.select2({});
                        modal.find('#create-group').click(function () {
                            const input = $(this).closest('.input-group').find('input');
                            if (input.val()) {
                                const id_project = input.data('id');
                                axios
                                    .post('/monitoring/groups', {
                                        monitoring_project_id: id_project,
                                        type: 'keyword',
                                        name: input.val(),
                                    })
                                    .then(function (response) {
                                        const newOption = new Option(response.data.name, response.data.id, false, true);
                                        group.append(newOption).trigger('change');
                                        input.val(null);
                                    })
                                    .catch(function () {
                                        toastr.error(@json(__('Something went wrong')));
                                    });
                            }
                        });
                    }

                    modal.find('.save-modal').click(function (e) {
                        const self = $(this);
                        const form = self.closest('.modal-content').find('form');
                        const action = form.attr('action');
                        const method = form.attr('method');
                        const data = {};

                        $.each(form.serializeArray(), function (inc, item) {
                            $.extend(data, { [item.name]: item.value });
                        });

                        if (!data.hasOwnProperty('monitoring_group_id') || data.monitoring_group_id.length < 1) {
                            e.preventDefault();
                            form.find('.invalid-feedback.monitoring_group_id').fadeIn().delay(3000).fadeOut();
                            return false;
                        }

                        if (data.query.length < 1) {
                            e.preventDefault();
                            form.find('.invalid-feedback.query').fadeIn().delay(3000).fadeOut();
                            return false;
                        }

                        axios({ method: method, url: action, data: data })
                            .then(function () {
                                self.closest('.modal').modal('hide');
                                toastr.success(@json(__('Queries added success')));
                                refreshList();
                            })
                            .catch(function (error) {
                                console.log(error);
                            });
                    });
                });
            }

            if (type === 'export-edit') {
                axios.get(`/monitoring/${projectId}/export/edit`).then(function (response) {
                    modal.find('.modal-content').html(response.data);
                    function syncExportRegionMode() {
                        var allRegions = !String(modal.find('#cabinetMonExportRegion').val() || '');
                        var $mode = modal.find('#cabinetMonExportMode');
                        var $financeOpt = $mode.find('option[value="finance"]');
                        if (allRegions) {
                            if ($mode.val() === 'finance') {
                                $mode.val('range');
                            }
                            $financeOpt.prop('disabled', true);
                            modal.find('#finance').addClass('d-none');
                        } else {
                            $financeOpt.prop('disabled', false);
                        }
                        if ($mode.val() === 'finance') {
                            modal.find('#finance').removeClass('d-none');
                        } else {
                            modal.find('#finance').addClass('d-none');
                        }
                    }
                    modal.find('select[name="mode"]').on('change', syncExportRegionMode);
                    modal.find('#cabinetMonExportRegion').on('change', syncExportRegionMode);
                    syncExportRegionMode();
                    modal.find('#startDatePicker, #endDatePicker').datetimepicker({
                        format: 'L',
                        locale: 'ru',
                    });
                    var $groups = modal.find('#cabinetMonExportGroups');
                    if ($groups.length && $.fn.select2) {
                        $groups.select2({
                            theme: 'bootstrap4',
                            width: '100%',
                            dropdownParent: modal,
                            placeholder: $groups.data('placeholder') || '',
                            allowClear: true,
                            closeOnSelect: false
                        });
                    }
                });
            }
        });

        $root.on('click', '.approve-project', function (e) {
            e.preventDefault();
            const self = $(this);
            const id =
                self.closest('[data-id]').data('id') ||
                self.closest('.cabinet-mon-v2-card').data('project-id') ||
                self.closest('tr').data('id');

            if (!id) {
                return;
            }

            axios
                .post(@json(route('approve.project')), { approve: 1, id: id })
                .then(function () {
                    toastr.success(@json(__('Monitoring v2 invite accepted')));
                    refreshList();
                })
                .catch(function () {
                    toastr.error(@json(__('Wrong request')));
                });
        });

        $root.on('click', '.cancel-project', function (e) {
            e.preventDefault();
            const self = $(this);
            const id =
                self.closest('[data-id]').data('id') ||
                self.closest('.cabinet-mon-v2-card').data('project-id') ||
                self.closest('tr').data('id');

            if (!id) {
                return;
            }

            axios
                .post(@json(route('approve.project')), { approve: 0, id: id })
                .then(function () {
                    toastr.success(@json(__('Request has been canceled')));
                    refreshList();
                })
                .catch(function () {
                    toastr.error(@json(__('Wrong request')));
                });
        });

        (function initInviteModal() {
            const $modal = $('#cabinetMonV2InviteModal');
            if (!$modal.length) {
                return;
            }

            let inviteMetaCache = null;
            let roleOptionsCache = [];
            /** @type {Object.<string, string>} userId -> role */
            let rosterRoles = {};
            const select2Ready = { teams: false, people: false };

            function inviteMode() {
                return String($modal.find('input[name="cabinet_mon_invite_mode"]:checked').val() || 'email');
            }

            function defaultRoleValue() {
                const selected = roleOptionsCache.find(function (o) {
                    return !!o.selected;
                });
                if (selected) {
                    return selected.val || selected.name || '';
                }
                const first = roleOptionsCache[0];
                return first ? first.val || first.name || '' : '';
            }

            function setInviteMode(mode) {
                const isTeam = mode === 'team';
                $modal.find('[data-mon-invite-pane="email"]').toggleClass('d-none', isTeam);
                $modal.find('[data-mon-invite-pane="team"]').toggleClass('d-none', !isTeam);
                $modal.find('[data-mon-invite-status-single]').toggleClass('d-none', isTeam);
                if (isTeam) {
                    ensureSelect2('teams');
                    ensureSelect2('people');
                    rebuildRoster();
                } else {
                    $modal.find('[data-mon-invite-roster-wrap]').addClass('d-none');
                }
            }

            function destroySelect2(kind) {
                const sel =
                    kind === 'teams' ? '#cabinetMonV2InviteTeams' : '#cabinetMonV2InvitePeople';
                const $sel = $(sel);
                if ($sel.length && $sel.hasClass('select2-hidden-accessible')) {
                    $sel.select2('destroy');
                }
                select2Ready[kind] = false;
            }

            function ensureSelect2(kind) {
                const sel =
                    kind === 'teams' ? '#cabinetMonV2InviteTeams' : '#cabinetMonV2InvitePeople';
                const $sel = $(sel);
                if (!$sel.length || !$.fn.select2 || select2Ready[kind]) {
                    return;
                }
                $sel.select2({
                    theme: 'bootstrap4',
                    width: '100%',
                    dropdownParent: $modal,
                    placeholder: $sel.data('placeholder') || '',
                    allowClear: true,
                });
                select2Ready[kind] = true;
            }

            function appendRoleOptions($select, selectedVal) {
                $select.empty();
                const pick = selectedVal || defaultRoleValue();
                (roleOptionsCache || []).forEach(function (opt) {
                    const val = opt.val || opt.name || '';
                    $select.append(
                        $('<option/>', {
                            value: val,
                            text: opt.text || opt.title || opt.name || '',
                            selected: val === pick,
                        })
                    );
                });
            }

            function fillRoleOptions(options) {
                roleOptionsCache = options || [];
                appendRoleOptions($('#cabinetMonV2InviteStatus'));
                appendRoleOptions($('#cabinetMonV2InviteBulkStatus'));
            }

            function fillInviteLists(meta) {
                const teams = (meta && meta.teams) || [];
                const people = (meta && meta.people) || [];
                const $teams = $('#cabinetMonV2InviteTeams');
                const $people = $('#cabinetMonV2InvitePeople');
                const $empty = $modal.find('[data-mon-invite-team-empty]');
                const $hint = $modal.find('[data-mon-invite-team-hint]');

                destroySelect2('teams');
                destroySelect2('people');
                $teams.empty();
                $people.empty();

                teams.forEach(function (t) {
                    $teams.append(
                        $('<option/>', {
                            value: String(t.id),
                            text: t.label || t.title || String(t.id),
                        })
                    );
                });
                people.forEach(function (p) {
                    $people.append(
                        $('<option/>', {
                            value: String(p.id),
                            text: p.label || p.email || String(p.id),
                        })
                    );
                });

                const empty = !teams.length && !people.length;
                $empty.toggleClass('d-none', !empty);
                $hint.toggleClass('d-none', empty);

                if (inviteMode() === 'team') {
                    ensureSelect2('teams');
                    ensureSelect2('people');
                }
                rebuildRoster();
            }

            function peopleById() {
                const map = {};
                ((inviteMetaCache && inviteMetaCache.people) || []).forEach(function (p) {
                    map[String(p.id)] = p;
                });
                return map;
            }

            function collectSelectedUserIds() {
                const ids = [];
                const seen = {};
                const metaTeams = (inviteMetaCache && inviteMetaCache.teams) || [];
                const teamMembers = {};
                metaTeams.forEach(function (t) {
                    teamMembers[String(t.id)] = t.member_ids || [];
                });
                ($('#cabinetMonV2InviteTeams').val() || []).forEach(function (tid) {
                    (teamMembers[String(tid)] || []).forEach(function (uid) {
                        const n = parseInt(uid, 10);
                        if (!n || seen[n]) {
                            return;
                        }
                        seen[n] = true;
                        ids.push(n);
                    });
                });
                ($('#cabinetMonV2InvitePeople').val() || []).forEach(function (v) {
                    const n = parseInt(v, 10);
                    if (!n || seen[n]) {
                        return;
                    }
                    seen[n] = true;
                    ids.push(n);
                });
                return ids;
            }

            function rebuildRoster() {
                const $wrap = $modal.find('[data-mon-invite-roster-wrap]');
                const $roster = $('#cabinetMonV2InviteRoster');
                if (inviteMode() !== 'team') {
                    $wrap.addClass('d-none');
                    $roster.empty();
                    return;
                }

                const ids = collectSelectedUserIds();
                const map = peopleById();
                const keep = {};
                ids.forEach(function (uid) {
                    keep[String(uid)] = true;
                    if (!rosterRoles[String(uid)]) {
                        rosterRoles[String(uid)] = defaultRoleValue();
                    }
                });
                Object.keys(rosterRoles).forEach(function (k) {
                    if (!keep[k]) {
                        delete rosterRoles[k];
                    }
                });

                $roster.empty();
                if (!ids.length) {
                    $wrap.addClass('d-none');
                    return;
                }

                $wrap.removeClass('d-none');
                ids.forEach(function (uid) {
                    const p = map[String(uid)] || {};
                    const label = p.label || p.email || String(uid);
                    const $row = $('<div/>', { class: 'cabinet-mon-v2-invite-roster__row' });
                    $row.append(
                        $('<div/>', {
                            class: 'cabinet-mon-v2-invite-roster__who',
                            text: label,
                        })
                    );
                    const $sel = $('<select/>', {
                        class: 'form-select form-select-sm cabinet-mon-v2-invite-roster__role',
                        'data-user-id': String(uid),
                    });
                    appendRoleOptions($sel, rosterRoles[String(uid)]);
                    $row.append($sel);
                    $roster.append($row);
                });
            }

            function loadInviteMeta() {
                const rolesReq = axios.get('/monitoring/get-user-status-options');
                const teamReq =
                    inviteMetaCache !== null
                        ? Promise.resolve({ data: inviteMetaCache })
                        : axios.get(@json(route('monitoring.team-invite-candidates')));

                return Promise.all([rolesReq, teamReq]).then(function (pair) {
                    fillRoleOptions(pair[0].data || []);
                    inviteMetaCache = {
                        teams: (pair[1].data && pair[1].data.teams) || [],
                        people: (pair[1].data && pair[1].data.people) || [],
                    };
                    fillInviteLists(inviteMetaCache);
                });
            }

            $modal.on('change', 'input[name="cabinet_mon_invite_mode"]', function () {
                setInviteMode(inviteMode());
            });

            $modal.on('change', '#cabinetMonV2InviteTeams, #cabinetMonV2InvitePeople', function () {
                rebuildRoster();
            });

            $modal.on('change', '#cabinetMonV2InviteRoster .cabinet-mon-v2-invite-roster__role', function () {
                const uid = String($(this).data('user-id') || '');
                if (uid) {
                    rosterRoles[uid] = String($(this).val() || '');
                }
            });

            $modal.on('change', '#cabinetMonV2InviteBulkStatus', function () {
                const role = String($(this).val() || '');
                $('#cabinetMonV2InviteRoster .cabinet-mon-v2-invite-roster__role').each(function () {
                    const uid = String($(this).data('user-id') || '');
                    $(this).val(role);
                    if (uid) {
                        rosterRoles[uid] = role;
                    }
                });
            });

            $modal.on('hidden.bs.modal', function () {
                destroySelect2('teams');
                destroySelect2('people');
                rosterRoles = {};
                $('#cabinetMonV2InviteEmail').val('');
                $('#cabinetMonV2InviteTeams').val(null);
                $('#cabinetMonV2InvitePeople').val(null);
                $('#cabinetMonV2InviteRoster').empty();
                $modal.find('[data-mon-invite-roster-wrap]').addClass('d-none');
                $('#cabinetMonV2InviteProjectId').val('');
                $('#cabinetMonInviteModeEmail').prop('checked', true);
                setInviteMode('email');
            });

            $('#cabinetMonV2InviteSubmit').on('click', function () {
                const projectId = $('#cabinetMonV2InviteProjectId').val();
                const mode = inviteMode();
                const $btn = $(this);
                if (!projectId) {
                    return;
                }

                const payload = { id: projectId };
                if (mode === 'team') {
                    const invites = [];
                    $('#cabinetMonV2InviteRoster .cabinet-mon-v2-invite-roster__role').each(function () {
                        const uid = parseInt($(this).data('user-id'), 10);
                        if (!uid) {
                            return;
                        }
                        invites.push({
                            user_id: uid,
                            status: String($(this).val() || ''),
                        });
                    });
                    if (!invites.length) {
                        toastr.error(@json(__('Monitoring invite pick users')));
                        return;
                    }
                    payload.invites = invites;
                } else {
                    const email = String($('#cabinetMonV2InviteEmail').val() || '').trim();
                    if (!email) {
                        toastr.error(@json(__('Monitoring invite pick email')));
                        return;
                    }
                    payload.email = email;
                    payload.status = $('#cabinetMonV2InviteStatus').val() || '';
                }

                $btn.prop('disabled', true);
                axios
                    .post(@json(route('approve.attach')), payload)
                    .then(function () {
                        toastr.success(@json(__('Request has been sent')));
                        $modal.modal('hide');
                        refreshList();
                    })
                    .catch(function () {
                        toastr.error(@json(__('Wrong mail')));
                    })
                    .finally(function () {
                        $btn.prop('disabled', false);
                    });
            });

            $root.on('click', '.add-user', function (e) {
                e.preventDefault();
                const id = $(this).data('id');
                if (!id) {
                    return;
                }
                $('#cabinetMonV2InviteProjectId').val(id);
                $('#cabinetMonInviteModeEmail').prop('checked', true);
                setInviteMode('email');
                loadInviteMeta()
                    .then(function () {
                        $modal.modal('show');
                    })
                    .catch(function () {
                        toastr.error(@json(__('Wrong request')));
                    });
            });
        })();

        $root.on('click', '.detach-user', function (e) {
            e.preventDefault();
            e.stopPropagation();
            const $self = $(this);
            const projectId = $self.data('project');
            const userId = Number($self.data('id'));
            const isSelf = userId === Number(@json(auth()->id()));
            const tip = (($self.closest('li').attr('aria-label') || '').split(' — ')[0] || '').trim();
            const title = isSelf ? 'Покинуть проект' : @json(__('Remove member'));
            const text = isSelf
                ? 'Вы уверены, что хотите покинуть проект?'
                : tip
                  ? 'Удалить «' + tip + '» из проекта?'
                  : @json(__('Detach user from project?'));
            const okLabel = isSelf ? 'Покинуть' : 'Удалить';

            function doDetach() {
                axios
                    .post(@json(route('user.detach')), {
                        project_id: projectId,
                        user_id: userId,
                    })
                    .then(refreshList)
                    .catch(function () {
                        toastr.error(@json(__('Wrong request')));
                    });
            }

            if (window.CabinetConfirm && typeof window.CabinetConfirm.show === 'function') {
                window.CabinetConfirm.show({
                    title: title,
                    text: text,
                    okLabel: okLabel,
                    danger: true,
                    onConfirm: doDetach,
                });
            } else if (window.confirm(text)) {
                doDetach();
            }
            return false;
        });

        $root.on('click', '.change-user-status', function (e) {
            e.preventDefault();
            const self = $(this);
            const user = self.attr('user-id');
            const project = self.attr('project-id');
            const $formModal = $('#cabinetMonV2FormModal');

            axios
                .get('/monitoring/get-user-status-options')
                .then(function (response) {
                    $formModal
                        .modal('show')
                        .BootstrapModalFormTemplates({
                            title: @json(__('Set user status')),
                            btnText: @json(__('Save')),
                            fields: [
                                {
                                    type: 'select',
                                    name: 'status',
                                    label: @json(__('User status')),
                                    params: response.data,
                                },
                            ],
                            onAgree: function (m) {
                                const formData = new FormData(m.find('form').get(0));
                                axios
                                    .post(@json(route('monitoring.user.project.status')), {
                                        user: user,
                                        project: project,
                                        status: formData.getAll('status')[0],
                                    })
                                    .then(function () {
                                        toastr.success(@json(__('Saved')));
                                        m.modal('hide');
                                        refreshList();
                                    })
                                    .catch(function () {
                                        toastr.error(@json(__('You must be administrator project.')));
                                    });
                            },
                        });
                });
            return false;
        });

        $root.on('click', '.copy-project', function () {
            axios.get($(this).data('action')).then(function (response) {
                if (response.statusText === 'OK') {
                    toastr.success(@json(__('Copy request sent')));
                }
            });
        });

        if (window.Echo) {
            window.Echo.private(`App.User.{{ auth()->id() }}`).listen('MonitoringProjectCopyProgress', function (e) {
                toastr.remove();
                toastr.info(e.message);
            });
        }
    })();
</script>
