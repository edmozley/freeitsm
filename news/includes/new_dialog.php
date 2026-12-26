<?php
/**
 * New: pick a template to start from (or a blank story) - the shared dialog (.modal). Filled by
 * assets/js/news.js from api/news/stories.php?action=options; a choice opens edit.php?template=N.
 */
?>
    <div class="modal" id="nwNewModal" aria-hidden="true">
        <div class="modal-content nw-new-modal">
            <div class="modal-header"><?php echo htmlspecialchars(t('news.new.title')); ?></div>
            <div class="modal-body">
                <p class="nw-dim"><?php echo htmlspecialchars(t('news.new.intro')); ?></p>
                <div class="nw-tpls" id="nwTemplates"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-nw-close="nwNewModal"><?php echo htmlspecialchars(t('common.cancel')); ?></button>
            </div>
        </div>
    </div>
