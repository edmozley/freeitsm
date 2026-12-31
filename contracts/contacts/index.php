<?php
/**
 * Contracts Module - Contacts
 */
session_start();
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once __DIR__ . '/../../includes/i18n.php';
require_once '../../includes/theme.php';
require_once '../../includes/timezone.php';
I18n::initFromSession();
Tz::init();
requireModuleAccess('contracts');

$current_page = 'contacts';
$path_prefix = '../../';
$translationNamespaces = ['common', 'contracts'];
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(I18n::getLocale()); ?>" data-theme="<?php echo htmlspecialchars(Theme::active()); ?>" data-theme-mode="<?php echo htmlspecialchars(Theme::mode()); ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(pageTitle('contracts', t('contracts.nav.contacts'))); ?></title>
    <script>window.translations = <?php echo json_encode(I18n::exportForJs($translationNamespaces), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;</script>
    <?php echo Tz::scriptTag(); ?>
    <script src="../../assets/js/tz.js?v=5"></script>
    <script src="../../assets/js/i18n.js?v=4"></script>
    <link rel="stylesheet" href="../../assets/css/theme.css?v=33">
    <link rel="stylesheet" href="../../assets/css/inbox.css?v=99">
    <style>
        body { --accent: var(--con-accent, #f59e0b); }

        /* Sidebar layout - matches contracts dashboard */
        .contracts-layout {
            display: flex;
            height: calc(100vh - 48px);
            background: var(--app-bg, #f5f5f5);
        }

        .contracts-sidebar {
            width: 260px;
            background: var(--surface, white);
            border-right: 1px solid var(--border, #ddd);
            padding: var(--space-5, 20px);
            overflow-y: auto;
            flex-shrink: 0;
        }

        .contracts-main {
            flex: 1;
            overflow-y: auto;
            padding: 30px;
        }

        .sidebar-section { margin-bottom: var(--space-6, 24px); }
        .sidebar-section h3 {
            font-size: var(--font-size-lg, 14px); font-weight: 600; color: var(--text, #333);
            margin: 0 0 var(--space-3, 12px) 0;
        }
        .sidebar-section h4 {
            font-size: var(--font-size-md, 13px); font-weight: 600; color: var(--text-muted, #555);
            margin: 14px 0 6px 0;
        }
        .sidebar-section h4:first-of-type { margin-top: 0; }

        .sidebar-stat {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: var(--space-2, 8px) var(--space-3, 12px);
            border-radius: var(--radius-md, 6px);
            font-size: var(--font-size-md, 13px);
            color: var(--text-muted, #555);
            cursor: default;
            margin-bottom: 2px;
        }
        .sidebar-stat .stat-value {
            font-weight: 700;
            font-size: var(--font-size-lg, 14px);
            color: var(--text, #333);
        }
        .sidebar-total {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 10px var(--space-3, 12px);
            border-radius: var(--radius-md, 6px);
            font-size: var(--font-size-lg, 14px);
            color: var(--text, #333);
            cursor: default;
            margin-bottom: var(--space-1, 4px);
            background: var(--surface-2, #fafafa);
        }
        .sidebar-total .stat-value {
            font-weight: 700;
            font-size: var(--font-size-xl, 16px);
        }

        .sidebar-add-btn {
            display: block;
            width: 100%;
            padding: 10px var(--space-4, 16px);
            background: var(--con-accent, #f59e0b);
            color: white;
            border: none;
            border-radius: var(--radius-md, 6px);
            font-size: var(--font-size-lg, 14px);
            font-weight: 500;
            cursor: pointer;
            transition: background 0.2s;
            text-align: center;
            text-decoration: none;
            box-sizing: border-box;
        }
        .sidebar-add-btn:hover { background: var(--con-accent-hover, #d97706); }

        /* Main content - matches contracts dashboard */
        .section-card {
            background: var(--surface, #fff); border-radius: var(--radius-xl, 10px);
            box-shadow: 0 2px 8px rgba(0,0,0,0.06); overflow: hidden;
        }
        .section-card .section-header {
            display: flex; justify-content: space-between; align-items: center;
            padding: 18px var(--space-6, 24px); border-bottom: 1px solid var(--border-soft, #eee);
        }
        .section-card .section-header h2 { margin: 0; font-size: var(--font-size-xl, 16px); font-weight: 600; color: var(--text, #333); }

        .section-card table { width: 100%; border-collapse: collapse; }
        .section-card table th {
            text-align: left; padding: var(--space-3, 12px) var(--space-6, 24px); font-size: var(--font-size-sm, 12px); font-weight: 600;
            color: var(--text-dim, #888); text-transform: uppercase; letter-spacing: 0.5px;
            border-bottom: 1px solid var(--border-soft, #eee); background: var(--surface-2, #fafafa);
        }
        .section-card table td {
            padding: 14px var(--space-6, 24px); font-size: var(--font-size-lg, 14px); color: var(--text, #333); border-bottom: 1px solid var(--border-soft, #f0f0f0);
        }
        .section-card table tr:last-child td { border-bottom: none; }
        .section-card table tr:hover { background: var(--surface-2, #fafafa); }
        .section-card table td a { color: var(--con-accent-hover, #b45309); text-decoration: none; }
        .section-card table td a:hover { color: var(--con-accent-hover, #d97706); text-decoration: underline; }

        .empty-state { text-align: center; padding: 40px; color: var(--text-dim, #999); }

        .action-btn {
            background: none; border: 1px solid var(--border, #ddd); color: var(--text-muted, #666); cursor: pointer;
            padding: 6px; margin-right: var(--space-1, 4px); border-radius: var(--radius-sm, 4px);
            display: inline-flex; align-items: center; justify-content: center; transition: all 0.2s;
        }
        .action-btn:hover { background: var(--surface-3, #f0f0f0); border-color: var(--con-accent, #f59e0b); color: var(--con-accent, #f59e0b); }
        .action-btn.delete { color: #d13438; }
        .action-btn.delete:hover { background: #fdf3f3; border-color: #d13438; color: #a00; }
        .action-btn svg { width: 16px; height: 16px; }

        .status-badge { display: inline-block; padding: var(--space-1, 4px) var(--space-2, 8px); border-radius: 3px; font-size: var(--font-size-sm, 12px); font-weight: 500; }
        .status-badge.active { background: #d4edda; color: #155724; }
        .status-badge.inactive { background: #f8d7da; color: #721c24; }

        /* Modal */
        .modal-content { padding: var(--space-5, 20px); max-width: 500px; }
        .modal-header { font-size: var(--font-size-3xl, 20px); font-weight: 600; margin-bottom: var(--space-5, 20px); color: var(--text, #333); padding: 0; border-bottom: none; }
        .modal .form-group { margin-bottom: 15px; }
        .modal .form-group label { display: block; margin-bottom: 5px; font-weight: 500; font-size: var(--font-size-md, 13px); color: var(--text, #333); }
        .modal .form-group input, .modal .form-group select { width: 100%; padding: var(--space-2, 8px) var(--space-3, 12px); border: 1px solid var(--border, #ddd); border-radius: var(--radius-sm, 4px); font-size: var(--font-size-lg, 14px); box-sizing: border-box; }
        /* #603: a contact's roles - ticks in the dialog, pills in the list */
        .modal .form-group .contact-roles { display: flex; flex-wrap: wrap; gap: var(--space-2, 8px) var(--space-4, 16px); }
        .modal .form-group .contact-roles label { display: inline-flex; align-items: center; gap: var(--space-1, 4px); margin: 0; font-weight: 400; }
        .modal .form-group .contact-roles input { width: auto; padding: 0; }
        .contact-role-pill { display: inline-block; margin: var(--space-1, 4px) var(--space-1, 4px) 0 0; padding: 0 var(--space-2, 8px); line-height: 1.7; border-radius: var(--radius-pill, 999px); background: var(--surface-hover, #f1f5f9); color: var(--text-muted, #475569); font-size: var(--font-size-xs, 11px); font-weight: 500; }
        .modal .form-group input:focus, .modal .form-group select:focus { outline: none; border-color: var(--con-accent, #f59e0b); box-shadow: 0 0 0 2px rgba(245, 158, 11, 0.1); }
        .modal .checkbox-label { display: flex; align-items: center; gap: var(--space-2, 8px); font-size: var(--font-size-lg, 14px); cursor: pointer; }
        .modal .checkbox-label input[type="checkbox"] { width: auto; }
        .modal-actions { margin-top: var(--space-5, 20px); }

        .btn-primary { background-color: var(--con-accent, #f59e0b); color: white; }
        .btn-primary:hover { background-color: var(--con-accent-hover, #d97706); }
    </style>
    <!-- Mobile layer: linked AFTER this page's own <style> so its @media rules win on ties. -->
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=217">
</head>
<body data-mobile-module="contracts" data-mobile-page="contracts-contacts">
    <?php include '../includes/header.php'; ?>

    <div class="contracts-layout">
        <!-- Left Sidebar -->
        <div class="contracts-sidebar">
            <div class="sidebar-section">
                <h3><?php echo htmlspecialchars(t('contracts.list.overview')); ?></h3>
                <div class="sidebar-total">
                    <span><?php echo htmlspecialchars(t('contracts.contacts.all_contacts')); ?></span>
                    <span class="stat-value" id="sideTotal">-</span>
                </div>
                <div id="overviewBreakdown"></div>
            </div>

            <div class="sidebar-section">
                <a href="#" class="sidebar-add-btn" onclick="openModal(); return false;">+ <?php echo htmlspecialchars(t('contracts.contacts.add_contact')); ?></a>
            </div>
        </div>

        <!-- Main Content -->
        <div class="contracts-main">
            <div class="section-card">
                <div class="section-header">
                    <h2><?php echo htmlspecialchars(t('contracts.nav.contacts')); ?></h2>
                </div>
                <table>
                    <thead>
                        <tr>
                            <th><?php echo htmlspecialchars(t('contracts.contacts.col_name')); ?></th>
                            <th><?php echo htmlspecialchars(t('contracts.contacts.col_job_title')); ?></th>
                            <th><?php echo htmlspecialchars(t('contracts.contacts.col_email')); ?></th>
                            <th><?php echo htmlspecialchars(t('contracts.contacts.col_mobile')); ?></th>
                            <th><?php echo htmlspecialchars(t('contracts.detail.supplier')); ?></th>
                            <th><?php echo htmlspecialchars(t('contracts.detail.status')); ?></th>
                            <th><?php echo htmlspecialchars(t('contracts.list.col_actions')); ?></th>
                        </tr>
                    </thead>
                    <tbody id="contactsList">
                        <tr><td colspan="7" class="empty-state"><?php echo htmlspecialchars(t('common.loading')); ?></td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="modal" id="editModal">
        <div class="modal-content">
            <div class="modal-header" id="modalTitle"><?php echo htmlspecialchars(t('contracts.contacts.add_contact')); ?></div>
            <div class="modal-body">
            <form id="editForm">
                <input type="hidden" id="itemId">
                <div class="form-group">
                    <label for="firstName"><?php echo htmlspecialchars(t('contracts.contacts.first_name')); ?></label>
                    <input type="text" id="firstName" required>
                </div>
                <div class="form-group">
                    <label for="surname"><?php echo htmlspecialchars(t('contracts.contacts.surname')); ?></label>
                    <input type="text" id="surname" required>
                </div>
                <div class="form-group">
                    <label for="email"><?php echo htmlspecialchars(t('contracts.contacts.col_email')); ?></label>
                    <input type="email" id="email">
                </div>
                <div class="form-group">
                    <label for="jobTitle"><?php echo htmlspecialchars(t('contracts.contacts.col_job_title')); ?></label>
                    <input type="text" id="jobTitle">
                </div>
                <?php /* #603: what this contact does for us - Contracts -> Settings -> Contact roles */ ?>
                <div class="form-group" id="contactRolesGroup" hidden>
                    <label><?php echo htmlspecialchars(t('contracts.contacts.roles')); ?></label>
                    <div class="contact-roles" id="contactRoles"></div>
                </div>
                <div class="form-group">
                    <label for="mobile"><?php echo htmlspecialchars(t('contracts.contacts.col_mobile')); ?></label>
                    <input type="text" id="mobile">
                </div>
                <div class="form-group">
                    <label for="directDial"><?php echo htmlspecialchars(t('contracts.contacts.direct_dial')); ?></label>
                    <input type="text" id="directDial">
                </div>
                <div class="form-group">
                    <label for="switchboard"><?php echo htmlspecialchars(t('contracts.contacts.switchboard')); ?></label>
                    <input type="text" id="switchboard">
                </div>
                <div class="form-group">
                    <label for="supplierId"><?php echo htmlspecialchars(t('contracts.detail.supplier')); ?></label>
                    <select id="supplierId">
                        <option value="">-- <?php echo htmlspecialchars(t('contracts.edit.none')); ?> --</option>
                    </select>
                </div>
                <div class="form-group">
                    <label class="toggle-label">
                        <span class="toggle-switch">
                            <input type="checkbox" id="itemActive" checked>
                            <span class="toggle-slider"></span>
                        </span>
                        <?php echo htmlspecialchars(t('contracts.status.active')); ?>
                    </label>
                </div>
            </form>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeModal()"><?php echo htmlspecialchars(t('common.cancel')); ?></button>
                <button type="submit" form="editForm" class="btn btn-primary"><?php echo htmlspecialchars(t('common.save')); ?></button>
            </div>
        </div>
    </div>

    <script>
        const API_BASE = '../../api/contracts/';
        let contacts = [];
        let suppliers = [];
        let contactRoles = [];   // #603: Contracts -> Settings -> Contact roles

        document.addEventListener('DOMContentLoaded', function() {
            loadSuppliers();
            loadContacts();
            loadContactRoles();
        });

        async function loadContactRoles() {
            try {
                const data = await (await fetch(API_BASE + 'get_contact_roles.php')).json();
                if (data.success) contactRoles = data.contact_roles || [];
            } catch (e) { console.error('Contact roles:', e); }
        }

        /** The role ticks: every role in use, plus any retired one this contact still has. */
        function drawRoleTicks(contact) {
            const mine = (contact && contact.roles ? contact.roles : []).map(r => r.id);
            const list = contactRoles.filter(r => r.is_active || mine.includes(r.id));
            document.getElementById('contactRolesGroup').hidden = list.length === 0;
            document.getElementById('contactRoles').innerHTML = list.map(r =>
                `<label><input type="checkbox" value="${r.id}"${mine.includes(r.id) ? ' checked' : ''}> ${escapeHtml(r.name)}</label>`).join('');
        }

        async function loadSuppliers() {
            try {
                const response = await fetch(API_BASE + 'get_suppliers.php');
                const data = await response.json();
                if (data.success) {
                    suppliers = data.suppliers;
                    const select = document.getElementById('supplierId');
                    select.innerHTML = '<option value="">-- ' + escapeHtml(window.t('contracts.edit.none')) + ' --</option>' +
                        suppliers.filter(s => s.is_active).map(s =>
                            `<option value="${s.id}">${escapeHtml(s.legal_name)}</option>`
                        ).join('');
                }
            } catch (error) { console.error('Error:', error); }
        }

        async function loadContacts() {
            try {
                const response = await fetch(API_BASE + 'get_contacts.php');
                const data = await response.json();
                if (data.success) {
                    contacts = data.contacts;
                    renderContacts();
                    renderOverview();
                }
            } catch (error) { console.error('Error:', error); }
        }

        function renderOverview() {
            document.getElementById('sideTotal').textContent = contacts.length;

            // Group by supplier, then split Active / Inactive
            const groups = {};
            contacts.forEach(c => {
                const supplierName = c.supplier_name || 'No supplier';
                const statusName = c.is_active ? 'Active' : 'Inactive';
                if (!groups[supplierName]) groups[supplierName] = {};
                groups[supplierName][statusName] = (groups[supplierName][statusName] || 0) + 1;
            });

            const supplierOrder = Object.keys(groups).sort((a, b) => {
                if (a === 'No supplier') return 1;
                if (b === 'No supplier') return -1;
                return a.localeCompare(b);
            });

            const container = document.getElementById('overviewBreakdown');
            if (supplierOrder.length === 0) {
                container.innerHTML = '<div style="font-size:var(--font-size-md, 13px);color:var(--text-dim, #999);padding:var(--space-2, 8px) var(--space-3, 12px);">' + escapeHtml(window.t('contracts.contacts.no_contacts_yet')) + '</div>';
                return;
            }

            const labelFor = (key) => {
                if (key === 'No supplier') return window.t('contracts.list.no_supplier');
                if (key === 'Active') return window.t('contracts.status.active');
                if (key === 'Inactive') return window.t('contracts.status.inactive');
                return key;
            };

            container.innerHTML = supplierOrder.map(supplierName => {
                const statuses = groups[supplierName];
                const statusOrder = ['Active', 'Inactive'].filter(s => statuses[s]);
                const rows = statusOrder.map(statusName =>
                    `<div class="sidebar-stat">
                        <span>${escapeHtml(labelFor(statusName))}</span>
                        <span class="stat-value">${statuses[statusName]}</span>
                    </div>`
                ).join('');
                return `<h4>${escapeHtml(labelFor(supplierName))}</h4>${rows}`;
            }).join('');
        }

        function renderContacts() {
            const tbody = document.getElementById('contactsList');
            if (contacts.length === 0) {
                tbody.innerHTML = '<tr><td colspan="7" class="empty-state">' + escapeHtml(window.t('contracts.contacts.empty')) + '</td></tr>';
                return;
            }
            tbody.innerHTML = contacts.map(c => `
                <tr>
                    <td><strong>${escapeHtml(c.first_name + ' ' + c.surname)}</strong>${(c.roles || []).length ? '<br>' + c.roles.map(r => `<span class="contact-role-pill">${escapeHtml(r.name)}</span>`).join('') : ''}</td>
                    <td>${escapeHtml(c.job_title || '-')}</td>
                    <td>${c.email ? `<a href="mailto:${escapeHtml(c.email)}">${escapeHtml(c.email)}</a>` : '-'}</td>
                    <td>${escapeHtml(c.mobile || '-')}</td>
                    <td>${c.supplier_id ? `<a href="../suppliers/view/?id=${c.supplier_id}">${escapeHtml(c.supplier_name)}</a>` : '-'}</td>
                    <td><span class="status-badge ${c.is_active ? 'active' : 'inactive'}">${c.is_active ? escapeHtml(window.t('contracts.status.active')) : escapeHtml(window.t('contracts.status.inactive'))}</span></td>
                    <td>
                        <button class="action-btn" onclick="editContact(${c.id})" title="${escapeHtml(window.t('common.edit'))}">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg>
                        </button>
                        <button class="action-btn delete" onclick="deleteContact(${c.id}, ${jsArg(c.first_name + ' ' + c.surname)})" title="${escapeHtml(window.t('common.delete'))}">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg>
                        </button>
                    </td>
                </tr>
            `).join('');
        }

        function openModal(contact = null) {
            document.getElementById('modalTitle').textContent = contact ? window.t('contracts.contacts.edit_contact') : window.t('contracts.contacts.add_contact');
            document.getElementById('itemId').value = contact ? contact.id : '';
            document.getElementById('firstName').value = contact ? contact.first_name : '';
            document.getElementById('surname').value = contact ? contact.surname : '';
            document.getElementById('jobTitle').value = contact ? (contact.job_title || '') : '';
            document.getElementById('email').value = contact ? (contact.email || '') : '';
            document.getElementById('mobile').value = contact ? (contact.mobile || '') : '';
            document.getElementById('directDial').value = contact ? (contact.direct_dial || '') : '';
            document.getElementById('switchboard').value = contact ? (contact.switchboard || '') : '';
            document.getElementById('supplierId').value = contact ? (contact.supplier_id || '') : '';
            document.getElementById('itemActive').checked = contact ? contact.is_active : true;
            drawRoleTicks(contact);
            document.getElementById('editModal').classList.add('active');
        }

        function closeModal() { document.getElementById('editModal').classList.remove('active'); }

        function editContact(id) {
            const c = contacts.find(x => x.id == id);
            if (c) openModal(c);
        }

        async function deleteContact(id, name) {
            if (!(await showConfirm({ title: window.t('common.delete'), message: window.t('contracts.contacts.delete_confirm', { name: name }), okLabel: window.t('common.delete'), okClass: 'danger' }))) return;
            try {
                const response = await fetch(API_BASE + 'delete_contact.php', {
                    method: 'POST', headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ id })
                });
                const data = await response.json();
                if (data.success) { showToast(window.t('contracts.contacts.toast_deleted'), 'success'); loadContacts(); }
                else showToast(window.t('contracts.settings.error_prefix') + ' ' + data.error, 'error');
            } catch (error) { showToast(window.t('contracts.contacts.toast_delete_failed'), 'error'); }
        }

        document.getElementById('editForm').addEventListener('submit', async function(e) {
            e.preventDefault();
            const id = document.getElementById('itemId').value;
            const payload = {
                first_name: document.getElementById('firstName').value.trim(),
                surname: document.getElementById('surname').value.trim(),
                job_title: document.getElementById('jobTitle').value.trim(),
                email: document.getElementById('email').value.trim(),
                mobile: document.getElementById('mobile').value.trim(),
                direct_dial: document.getElementById('directDial').value.trim(),
                switchboard: document.getElementById('switchboard').value.trim(),
                supplier_id: document.getElementById('supplierId').value || null,
                is_active: document.getElementById('itemActive').checked ? 1 : 0
            };
            // #603: the roles - sent only when the list loaded, so a failed load never clears them
            if (!document.getElementById('contactRolesGroup').hidden) payload.role_ids = Array.from(document.querySelectorAll('#contactRoles input:checked')).map(x => Number(x.value));
            if (id) payload.id = parseInt(id);
            try {
                const response = await fetch(API_BASE + 'save_contact.php', {
                    method: 'POST', headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(payload)
                });
                const data = await response.json();
                if (data.success) { closeModal(); showToast(window.t('contracts.contacts.toast_saved'), 'success'); loadContacts(); }
                else showToast(window.t('contracts.settings.error_prefix') + ' ' + data.error, 'error');
            } catch (error) { showToast(window.t('contracts.contacts.toast_save_failed'), 'error'); }
        });

        let modalMouseDownTarget = null;
        document.getElementById('editModal').addEventListener('mousedown', function(e) { modalMouseDownTarget = e.target; });
        document.getElementById('editModal').addEventListener('click', function(e) {
            if (e.target === this && modalMouseDownTarget === this) closeModal();
        });

        function escapeHtml(text) {
            if (!text) return '';
            const div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        }
    </script>
    <script src="../../assets/js/mobile.js?v=101"></script>
</body>
</html>
