/**
 * Profile photos (discussion #545): the Upload and Remove buttons on an avatar.
 *
 * The buttons come from personPhotoControlsHtml() (includes/person_photos.php) and carry
 * everything needed: data-pp-type (user|analyst), data-pp-id and data-pp-url (the endpoint,
 * api/people/photo.php). The server decides who may change which photo; these buttons only
 * appear for someone it would allow. After a change the page reloads, so every avatar on it
 * (and the header's) shows the new picture - unless the page takes the change itself: it
 * listens for 'pp:changed' (detail {type, id, version}, version null when removed) and calls
 * preventDefault(). The Analysts page does, so an open edit dialog keeps its unsaved fields.
 *
 * Needs toast.js and confirm.js; csrf.js adds the token to the POST.
 */
(function () {
    'use strict';
    var tf = function (k, en) { return (typeof window.t === 'function' && window.t(k) !== k) ? window.t(k) : en; };

    function changed(btn, version) {
        var ev = new CustomEvent('pp:changed', { cancelable: true,
            detail: { type: btn.dataset.ppType, id: Number(btn.dataset.ppId), version: version } });
        if (document.dispatchEvent(ev)) setTimeout(function () { location.reload(); }, 400);
    }

    function post(btn, body) {
        return fetch(btn.dataset.ppUrl, { method: 'POST', body: body, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (j) {
                if (!j || !j.success) throw new Error((j && j.error) || tf('common.person_photo.failed', 'The photo could not be saved.'));
                return j;
            });
    }

    function upload(btn) {
        var input = document.createElement('input');
        input.type = 'file';
        input.accept = 'image/jpeg,image/png,image/webp';
        input.addEventListener('change', function () {
            var file = input.files && input.files[0];
            if (!file) return;
            if (file.size > 5 * 1048576) { window.showToast(tf('common.person_photo.too_big', 'A photo can be at most 5 MB.'), 'error'); return; }
            var fd = new FormData();
            fd.append('action', 'upload');
            fd.append('type', btn.dataset.ppType);
            fd.append('id', btn.dataset.ppId);
            fd.append('photo', file, file.name);
            btn.disabled = true;
            post(btn, fd).then(function (j) {
                window.showToast(tf('common.person_photo.saved', 'Photo saved'), 'success');
                var m = /[?&]v=([^&]+)/.exec(j.url || '');
                btn.disabled = false;
                changed(btn, m ? decodeURIComponent(m[1]) : String(Date.now()));
            }).catch(function (e) {
                btn.disabled = false;
                window.showToast(e.message, 'error', 8000);
            });
        });
        input.click();
    }

    function remove(btn) {
        window.showConfirm({
            title: tf('common.person_photo.remove_confirm_title', 'Remove this photo?'),
            message: tf('common.person_photo.remove_confirm', 'Initials show instead. A photo from a directory comes back at the next sync unless one is set by hand.'),
            okLabel: tf('common.remove', 'Remove'),
            okClass: 'danger'
        }).then(function (ok) {
            if (!ok) return;
            var fd = new FormData();
            fd.append('action', 'remove');
            fd.append('type', btn.dataset.ppType);
            fd.append('id', btn.dataset.ppId);
            post(btn, fd).then(function () { changed(btn, null); })
                .catch(function (e) { window.showToast(e.message, 'error', 8000); });
        });
    }

    document.addEventListener('click', function (ev) {
        var up = ev.target.closest('[data-pp-upload]');
        if (up) { ev.preventDefault(); upload(up); return; }
        var rm = ev.target.closest('[data-pp-remove]');
        if (rm) { ev.preventDefault(); remove(rm); }
    });
})();
