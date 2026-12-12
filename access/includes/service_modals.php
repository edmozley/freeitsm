<?php
/**
 * Access: "Remove somebody" (asks why) - the one dialog left on a service's page
 * (Access-Module-Design). The editor is on the page itself: includes/service_editor.php.
 */
?>
    <div class="modal" id="asRemoveModal">
        <div class="modal-content" style="max-width: 520px;">
            <div class="modal-header" id="asRemoveTitle"></div>
            <div class="modal-body">
                <div class="form-group">
                    <label for="asRemoveReason"><?php echo htmlspecialchars(t('forms.svc.r_reason')); ?></label>
                    <textarea id="asRemoveReason" rows="3" maxlength="500"></textarea>
                    <small class="asv-hint"><?php echo htmlspecialchars(t('forms.svc.r_hint')); ?></small>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="AccessServices.closeRemove()"><?php echo htmlspecialchars(t('common.cancel')); ?></button>
                <button type="button" class="btn btn-danger" id="asRemoveBtn" onclick="AccessServices.confirmRemove()"><?php echo htmlspecialchars(t('forms.svc.m_remove')); ?></button>
            </div>
        </div>
    </div>
