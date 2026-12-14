/**
 * fileSnapshot(file) - a copy of a chosen file's bytes, read now (GH #557).
 *
 * WHY
 * ---
 * A File from an <input type="file"> is a reference to the file on disk, not a
 * copy. A two-step import (Preview, then Import) that sends `input.files[0]`
 * twice reads the disk twice, so:
 *   - if the file is fixed and saved between Preview and Import, what is
 *     imported is not what was previewed;
 *   - if it is fixed and saved after a failed preview, Chrome refuses to send it
 *     at all (net::ERR_UPLOAD_FILE_CHANGED) and the screen could only say "The
 *     import failed" - which reads as "it used my old file".
 *
 * So Preview takes a snapshot with this helper and Import sends that snapshot:
 * the bytes imported are exactly the bytes previewed. When the disk copy has
 * changed since it was chosen, reading it rejects with err.code === 'changed',
 * and the caller tells the person to choose the file again.
 *
 * TRAP: never send input.files[0] straight to the Import (apply) step - send
 * the snapshot the preview read, or the import and its preview can differ.
 *
 * Used by: system/cost-centres/index.php, system/accounts/index.php.
 */
(function () {
    'use strict';

    /**
     * Reads the chosen file into memory now and returns a new File holding those bytes.
     *
     * @param {File} file  the file from an <input type="file">
     * @returns {Promise<File>} rejects with an Error whose code is 'changed' when the file can no longer be read as chosen
     */
    window.fileSnapshot = async function (file) {
        try {
            const bytes = await file.arrayBuffer();
            return new File([bytes], file.name, { type: file.type, lastModified: file.lastModified });
        } catch (e) {
            // NotReadableError: the file changed (or moved) on disk after it was chosen.
            const err = new Error('The file changed after it was chosen.');
            err.code = 'changed';
            throw err;
        }
    };
})();
