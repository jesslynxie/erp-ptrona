        // ============================================================================
        // EMPLOYEES & ACCESS CONTROL (khusus Master Admin)
        // Endpoint: get_employees | create_employee | update_employee | reset_employee_password | delete_employee
        // Server memeriksa ulang role Master dari database; UI ini hanya menyembunyikan kontrol.
        // ============================================================================
        const EMP_MODULE_LABELS = {
            crm: 'CRM', sales: 'Sales', purchase: 'Purchase', inventory: 'Inventory', manufacturing: 'Manufacturing',
            accounting: 'Accounting', dashboard: 'Dashboard', products: 'Products', contacts: 'Contacts'
        };
        const empState = {
            list: [], roles: [], modules: Object.keys(EMP_MODULE_LABELS),
            loaded: false, loading: false, tried: false,
            mode: 'create', id: null, dirty: false, saving: false, pwId: null
        };
        const empEl = (id) => document.getElementById(id);
        function empIsMaster() { return currentRole === 'Master'; }

        async function loadEmployees(silent = false) {
            if (!empIsMaster() || empState.loading) return;
            empState.loading = true;
            empState.tried = true;
            try {
                const res = await apiCall('get_employees', { silent: true });
                empState.list = res.data?.employees || [];
                empState.roles = res.data?.roles || [];
                if (res.data?.modules?.length) empState.modules = res.data.modules;
                empState.loaded = true;
            } catch (err) {
                if (!silent) showToast(err.message, 'error');
            } finally {
                empState.loading = false;
                renderEmployees();
            }
        }

        function renderEmployees() {
            const eb = document.getElementById('employees-body');
            if (!eb) return;
            const u = currentUser();
            if (!u) { eb.innerHTML = ''; return; }
            const master = empIsMaster();
            document.querySelectorAll('[data-emp-master-only]').forEach(el => el.classList.toggle('hidden', !master));

            const pill = (active) => `<span class="px-2 py-0.5 rounded-full text-[10px] font-semibold ${active ? 'bg-emerald-100 text-emerald-700' : 'bg-slate-200 text-slate-600'}">${active ? 'Aktif' : 'Nonaktif'}</span>`;
            const ownRow = () => `<tr><td class="p-3 font-semibold">${escapeHTML(u.name)}</td><td class="p-3 text-slate-500">${escapeHTML(u.email || '-')}</td><td class="p-3 font-mono">${escapeHTML(u.role)}</td><td class="p-3 text-slate-500">${escapeHTML((u.allowed_modules || []).join(', '))}</td><td class="p-3">${pill(true)}</td>${master ? '<td class="p-3"></td>' : ''}</tr>`;

            if (!master) { eb.innerHTML = ownRow(); return; }
            if (!empState.loaded) {
                eb.innerHTML = ownRow();
                if (!empState.tried) loadEmployees(true);
                return;
            }
            if (!empState.list.length) {
                eb.innerHTML = '<tr><td colspan="6" class="p-4 text-center text-slate-400">Belum ada karyawan.</td></tr>';
                return;
            }

            const btn = 'px-2 py-1 rounded-md text-[11px] font-semibold disabled:opacity-40 disabled:cursor-not-allowed';
            eb.innerHTML = empState.list.map(e => {
                const self = e.id === u.id;
                const active = Number(e.is_active) === 1;
                const mods = e.role === 'Master'
                    ? 'Semua modul (termasuk Employees)'
                    : ((e.allowed_modules || []).map(m => EMP_MODULE_LABELS[m] || m).join(', ') || '-');
                const id = escapeHTML(e.id);
                return `<tr class="${active ? '' : 'bg-slate-50 text-slate-500'}">
                    <td class="p-3"><div class="font-semibold">${escapeHTML(e.name)}</div><div class="text-[10px] font-mono text-slate-400">${id}</div></td>
                    <td class="p-3 text-slate-500">${escapeHTML(e.email || '-')}</td>
                    <td class="p-3 font-mono">${escapeHTML(e.role)}</td>
                    <td class="p-3 text-slate-500">${escapeHTML(mods)}</td>
                    <td class="p-3">${pill(active)}</td>
                    <td class="p-3 text-right whitespace-nowrap space-x-1">
                        <button type="button" class="${btn} bg-slate-200 hover:bg-slate-300 text-slate-700" onclick="openEmployeeModal('${id}')">Edit</button>
                        <button type="button" class="${btn} bg-sky-100 hover:bg-sky-200 text-sky-800" onclick="openEmployeePwModal('${id}')">Reset Password</button>
                        <button type="button" class="${btn} bg-amber-100 hover:bg-amber-200 text-amber-800" ${self ? 'disabled title="Akun Anda sendiri tidak dapat dinonaktifkan"' : ''} onclick="toggleEmployeeActive('${id}')">${active ? 'Nonaktifkan' : 'Aktifkan'}</button>
                        <button type="button" class="${btn} bg-rose-100 hover:bg-rose-200 text-rose-800" ${self ? 'disabled title="Akun Anda sendiri tidak dapat dihapus"' : ''} onclick="deleteEmployee('${id}')">Hapus</button>
                    </td>
                </tr>`;
            }).join('');
        }

        // ---------- Modal tambah / edit ----------
        function empMarkDirty() { empState.dirty = true; }

        function empRoleDefaults(code) {
            const r = empState.roles.find(x => x.code === code);
            return r ? (r.default_modules || []) : [];
        }

        function empRenderModuleChecks(selected, locked) {
            empEl('emp-f-modules').innerHTML = empState.modules.map(m => `
                <label class="flex items-center gap-2 px-2 py-1.5 border rounded-lg ${locked ? 'bg-slate-50 text-slate-400' : 'cursor-pointer hover:bg-slate-50'}">
                    <input type="checkbox" value="${escapeHTML(m)}" ${selected.includes(m) ? 'checked' : ''} ${locked ? 'disabled' : ''} onchange="empMarkDirty()">
                    ${escapeHTML(EMP_MODULE_LABELS[m] || m)}
                </label>`).join('');
            empEl('emp-master-note').classList.toggle('hidden', !locked);
        }

        // Pilih role -> modul default role terisi otomatis; masih bisa dicentang/dilepas per karyawan.
        function empOnRoleChange() {
            const role = empEl('emp-f-role').value;
            const master = role === 'Master';
            empRenderModuleChecks(master ? empState.modules : empRoleDefaults(role), master);
            empEl('emp-reset-defaults').classList.toggle('hidden', master);
            empMarkDirty();
        }

        function empShowErrors(errors = {}, message = '') {
            document.querySelectorAll('#emp-modal [data-emp-err]').forEach(p => {
                const msg = errors[p.dataset.empErr];
                p.textContent = msg || '';
                p.classList.toggle('hidden', !msg);
            });
            const alertBox = empEl('emp-modal-alert');
            const generic = message && !Object.keys(errors).length ? message : '';
            alertBox.textContent = generic;
            alertBox.classList.toggle('hidden', !generic);
        }

        function empSetSaving(on) {
            empState.saving = on;
            const save = empEl('emp-modal-save');
            save.disabled = on;
            save.textContent = on ? 'Menyimpan...' : 'Simpan';
            empEl('emp-modal-cancel').disabled = on;
        }

        async function openEmployeeModal(id = null) {
            if (!empIsMaster()) return showToast('Hanya Master Admin yang dapat mengelola karyawan.', 'error');
            if (!empState.roles.length) await loadEmployees();
            if (!empState.roles.length) return;
            const edit = id !== null;
            const rec = edit ? empState.list.find(e => e.id === id) : null;
            if (edit && !rec) return showToast('Data karyawan tidak ditemukan. Muat ulang daftar.', 'error');

            empState.mode = edit ? 'edit' : 'create';
            empState.id = edit ? id : null;
            empShowErrors();
            empEl('emp-modal-title').textContent = edit ? `${rec.name} (${rec.id})` : 'Karyawan Baru';
            empEl('emp-f-name').value = rec ? rec.name : '';
            empEl('emp-f-email').value = rec ? rec.email : '';
            empEl('emp-f-password').value = '';
            empEl('emp-pw-row').classList.toggle('hidden', edit);
            empEl('emp-f-active').checked = rec ? Number(rec.is_active) === 1 : true;
            empEl('emp-f-active').disabled = !!(rec && rec.id === currentUser().id);

            const roleSel = empEl('emp-f-role');
            roleSel.innerHTML = (edit ? '' : '<option value="">- Pilih role -</option>') + empState.roles.map(r =>
                `<option value="${escapeHTML(r.code)}">${escapeHTML(r.name || r.code)}</option>`).join('');
            roleSel.value = rec ? rec.role : '';
            roleSel.disabled = !!(rec && rec.id === currentUser().id);

            const master = rec ? rec.role === 'Master' : false;
            empRenderModuleChecks(rec ? (master ? empState.modules : rec.allowed_modules || []) : [], master);
            empEl('emp-reset-defaults').classList.toggle('hidden', master);
            empState.dirty = false;
            empEl('emp-modal').classList.remove('hidden');
            empEl('emp-f-name').focus();
        }

        function closeEmployeeModal(force = false) {
            const modal = empEl('emp-modal');
            if (!modal || modal.classList.contains('hidden') || empState.saving) return;
            if (!force && empState.dirty && !confirm('Perubahan belum disimpan. Buang perubahan?')) return;
            modal.classList.add('hidden');
            empState.dirty = false;
        }

        function empCollect() {
            return {
                name: empEl('emp-f-name').value.trim(),
                email: empEl('emp-f-email').value.trim().toLowerCase(),
                role: empEl('emp-f-role').value,
                is_active: empEl('emp-f-active').checked ? 1 : 0,
                allowed_modules: Array.from(empEl('emp-f-modules').querySelectorAll('input[type=checkbox]:checked')).map(i => i.value),
                password: empEl('emp-f-password').value
            };
        }

        function empPasswordError(pw) {
            if (!pw) return 'Password wajib diisi.';
            if (pw.length < 8) return 'Password minimal 8 karakter.';
            if (!/[A-Za-z]/.test(pw) || !/\d/.test(pw)) return 'Password harus mengandung huruf dan angka.';
            return '';
        }

        async function saveEmployee() {
            if (empState.saving) return;
            const v = empCollect();
            const edit = empState.mode === 'edit';
            const errs = {};
            if (!v.name) errs.name = 'Nama karyawan wajib diisi.';
            if (!v.email) errs.email = 'Email wajib diisi.';
            else if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v.email)) errs.email = 'Format email tidak valid.';
            if (!v.role) errs.role = 'Role wajib dipilih.';
            if (v.role && v.role !== 'Master' && !v.allowed_modules.length) errs.allowed_modules = 'Pilih minimal satu modul akses.';
            if (!edit) { const pe = empPasswordError(v.password); if (pe) errs.password = pe; }
            empShowErrors(errs);
            if (Object.keys(errs).length) return showToast('Periksa isian yang ditandai merah.', 'error');

            const payload = { name: v.name, email: v.email, role: v.role, is_active: v.is_active, allowed_modules: v.allowed_modules };
            if (edit) payload.id = empState.id; else payload.password = v.password;

            empSetSaving(true);
            try {
                const res = await apiCall(edit ? 'update_employee' : 'create_employee', { method: 'POST', body: JSON.stringify(payload), silent: true });
                showToast(res.message, 'success');
                logAudit(res.message);
                empSetSaving(false);
                closeEmployeeModal(true);
                await loadEmployees(true);
            } catch (err) {
                empSetSaving(false);
                empShowErrors(err.data?.errors || {}, err.message);
                showToast(err.message, 'error');
            }
        }

        // ---------- Aksi baris: aktif/nonaktif, hapus ----------
        async function empRunAction(action, payload) {
            try {
                const res = await apiCall(action, { method: 'POST', body: JSON.stringify(payload), silent: true });
                showToast(res.message, 'success');
                logAudit(res.message);
                await loadEmployees(true);
                return true;
            } catch (err) {
                showToast(err.message, 'error');
                return false;
            }
        }

        async function toggleEmployeeActive(id) {
            const e = empState.list.find(x => x.id === id);
            if (!e) return;
            const to = Number(e.is_active) === 1 ? 0 : 1;
            const msg = to === 0
                ? `Nonaktifkan akun ${e.name} (${e.id})?\nKaryawan tidak dapat login lagi, riwayat transaksi tetap tersimpan.`
                : `Aktifkan kembali akun ${e.name} (${e.id})?`;
            if (!confirm(msg)) return;
            await empRunAction('update_employee', { id, is_active: to });
        }

        async function deleteEmployee(id) {
            const e = empState.list.find(x => x.id === id);
            if (!e) return;
            if (!confirm(`Hapus permanen akun ${e.name} (${e.id})?\nTindakan ini tidak dapat dibatalkan. Jika karyawan sudah punya riwayat transaksi, sistem akan menolak dan sebaiknya akun dinonaktifkan saja.`)) return;
            await empRunAction('delete_employee', { id });
        }

        // ---------- Reset password ----------
        function openEmployeePwModal(id) {
            const e = empState.list.find(x => x.id === id);
            if (!e) return;
            empState.pwId = id;
            empEl('emp-pw-title').textContent = `Reset Password - ${e.name}`;
            empEl('emp-pw-new').value = '';
            empEl('emp-pw-confirm').value = '';
            empEl('emp-pw-alert').classList.add('hidden');
            empEl('emp-pw-modal').classList.remove('hidden');
            empEl('emp-pw-new').focus();
        }

        function closeEmployeePwModal() {
            empEl('emp-pw-modal').classList.add('hidden');
            empEl('emp-pw-new').value = '';
            empEl('emp-pw-confirm').value = '';
            empState.pwId = null;
        }

        async function saveEmployeePassword() {
            const pw = empEl('emp-pw-new').value;
            const box = empEl('emp-pw-alert');
            const showErr = (m) => { box.textContent = m; box.classList.remove('hidden'); };
            const pe = empPasswordError(pw);
            if (pe) return showErr(pe);
            if (pw !== empEl('emp-pw-confirm').value) return showErr('Konfirmasi password tidak sama.');
            const btn = empEl('emp-pw-save');
            btn.disabled = true;
            try {
                const res = await apiCall('reset_employee_password', { method: 'POST', body: JSON.stringify({ id: empState.pwId, new_password: pw }), silent: true });
                showToast(res.message, 'success');
                logAudit(res.message);
                closeEmployeePwModal();
            } catch (err) {
                showErr(err.data?.errors?.new_password || err.message);
            } finally {
                btn.disabled = false;
            }
        }

