<?php
/**
 * Access: the service editor, on the page (Access-Module-Design) - the "Details" tab of a
 * service's page, and the whole of the New page. It was a dialog over the list, but with
 * ten fields and a list of groups it scrolled inside its own box. The id asEditModal is
 * kept because forms-access-services.css styles the editor by it.
 */
?>
<div id="asEditModal" class="acc-editor">
    <h3 class="acc-editor-title" id="asEditTitle"></h3>

                <div class="form-group" id="asCompanyRow" style="display:none">
                    <label for="asCompany"><?php echo htmlspecialchars(t('forms.svc.f_company')); ?></label>
                    <select id="asCompany"></select>
                </div>
                <div class="form-group">
                    <label for="asName"><?php echo htmlspecialchars(t('forms.svc.f_name')); ?></label>
                    <input type="text" id="asName" maxlength="150" placeholder="<?php echo htmlspecialchars(t('forms.svc.f_name_ph')); ?>">
                </div>
                <div class="form-group">
                    <label for="asDesc"><?php echo htmlspecialchars(t('forms.svc.f_desc')); ?></label>
                    <textarea id="asDesc" maxlength="1000" rows="2"></textarea>
                </div>
                <div class="form-group">
                    <label><?php echo htmlspecialchars(t('forms.svc.f_owner')); ?></label>
                    <div class="asv-kind" role="radiogroup">
                        <label><input type="radio" name="asOwnerKind" value="person"> <?php echo htmlspecialchars(t('forms.svc.owner_person')); ?></label>
                        <label><input type="radio" name="asOwnerKind" value="group"> <?php echo htmlspecialchars(t('forms.svc.owner_group')); ?></label>
                        <label><input type="radio" name="asOwnerKind" value="none"> <?php echo htmlspecialchars(t('forms.svc.owner_none')); ?></label>
                    </div>
                    <div class="asv-pick" id="asOwnerPick"></div>
                    <select id="asOwnerGroup" hidden></select>
                    <small class="asv-hint"><?php echo htmlspecialchars(t('forms.svc.f_owner_hint')); ?></small>
                </div>
                <div class="form-group">
                    <label><?php echo htmlspecialchars(t('forms.svc.f_deputy')); ?></label>
                    <div class="asv-pick" id="asDeputyPick"></div>
                    <small class="asv-hint"><?php echo htmlspecialchars(t('forms.svc.f_deputy_hint')); ?></small>
                </div>
                <?php /* GH #574: the business people who authorise access to it - approve only.
                         Hidden until Database Verification has added the table. */ ?>
                <div class="form-group" id="asApproversRow" hidden>
                    <label><?php echo htmlspecialchars(t('access.service.approvers')); ?></label>
                    <div class="asv-chips" id="asApproverChips"></div>
                    <div class="asv-approver-add">
                        <div class="asv-pick" id="asApproverPick"></div>
                        <select id="asApproverGroup" aria-label="<?php echo htmlspecialchars(t('access.service.approvers_group')); ?>"></select>
                    </div>
                    <small class="asv-hint"><?php echo htmlspecialchars(t('access.service.approvers_hint')); ?></small>
                </div>
                <div class="form-group" id="asNeedsRequestRow" hidden>
                    <label class="asv-inline"><input type="checkbox" id="asNeedsRequest"> <?php echo htmlspecialchars(t('access.service.needs_request')); ?></label>
                    <small class="asv-hint"><?php echo htmlspecialchars(t('access.service.needs_request_hint')); ?></small>
                </div>
                <div class="form-group">
                    <label><?php echo htmlspecialchars(t('forms.svc.f_groups')); ?></label>
                    <small class="asv-hint" style="margin: 0 0 var(--space-2, 8px);"><?php echo htmlspecialchars(t('forms.svc.f_groups_hint')); ?></small>
                    <div class="asv-groups" id="asGroups"></div>
                    <button type="button" class="btn btn-secondary btn-sm" onclick="AccessServices.addGroup()"><?php echo htmlspecialchars(t('forms.svc.add_group')); ?></button>
                </div>
                <div class="form-group">
                    <label class="asv-inline"><input type="checkbox" id="asNoApproval"> <?php echo htmlspecialchars(t('forms.svc.f_no_approval')); ?></label>
                    <small class="asv-hint"><?php echo htmlspecialchars(t('forms.svc.f_no_approval_hint')); ?></small>
                </div>
                <?php /* GH #505 stage 3: how a member gives it up on the portal, and how the owner's own
                         changes take effect. Stored since stage 1 (AccessServicesService::save()). */ ?>
                <div class="form-group">
                    <label for="asRemoval"><?php echo htmlspecialchars(t('forms.svc.f_removal')); ?></label>
                    <select id="asRemoval">
                        <option value="none"><?php echo htmlspecialchars(t('forms.svc.removal_none')); ?></option>
                        <option value="owner"><?php echo htmlspecialchars(t('forms.svc.removal_owner')); ?></option>
                        <option value="form"><?php echo htmlspecialchars(t('forms.svc.removal_form')); ?></option>
                    </select>
                    <select id="asRemovalForm" hidden style="margin-top:6px;"></select>
                    <small class="asv-hint"><?php echo htmlspecialchars(t('forms.svc.f_removal_hint')); ?></small>
                </div>
                <div class="form-group">
                    <label for="asMinMembers"><?php echo htmlspecialchars(t('forms.svc.f_min_members')); ?></label>
                    <input type="number" id="asMinMembers" min="0" max="10000" step="1" style="max-width:120px;" placeholder="0">
                    <small class="asv-hint"><?php echo htmlspecialchars(t('forms.svc.f_min_members_hint')); ?></small>
                </div>
                <div class="form-group">
                    <label for="asOwnerChange"><?php echo htmlspecialchars(t('forms.svc.f_owner_change')); ?></label>
                    <select id="asOwnerChange">
                        <option value="immediate"><?php echo htmlspecialchars(t('forms.svc.owner_change_immediate')); ?></option>
                        <option value="manager"><?php echo htmlspecialchars(t('forms.svc.owner_change_manager')); ?></option>
                    </select>
                    <small class="asv-hint"><?php echo htmlspecialchars(t('forms.svc.f_owner_change_hint')); ?></small>
                </div>
                <?php /* Access reviews (stage 2): how often this service is reviewed. Hidden until
                         Database Verification has added review_months (the list says null). */ ?>
                <div class="form-group" id="asReviewRow">
                    <label for="asReviewMonths"><?php echo htmlspecialchars(t('access.service.review_every')); ?></label>
                    <select id="asReviewMonths">
                        <option value="0"><?php echo htmlspecialchars(t('access.service.review_never')); ?></option>
                        <?php foreach ([1, 3, 6, 12] as $m): ?>
                        <option value="<?php echo $m; ?>"><?php echo htmlspecialchars($m === 1 ? t('access.service.review_1') : t('access.service.review_months', ['n' => $m])); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <small class="asv-hint"><?php echo htmlspecialchars(t('access.service.review_hint')); ?></small>
                </div>
                <?php /* Stage 4: access for a limited time - the default when the giver picks no end date. */ ?>
                <div class="form-group" id="asDaysRow">
                    <label for="asDefaultDays"><?php echo htmlspecialchars(t('access.service.lasts')); ?></label>
                    <select id="asDefaultDays">
                        <option value="0"><?php echo htmlspecialchars(t('access.service.lasts_forever')); ?></option>
                        <?php foreach (AccessServicesService::DEFAULT_DAYS as $dd): ?>
                        <option value="<?php echo $dd; ?>"><?php echo htmlspecialchars(t('access.service.lasts_days', ['n' => $dd])); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <small class="asv-hint"><?php echo htmlspecialchars(t('access.service.lasts_hint')); ?></small>
                </div>
                <?php /* Stage 3: high = privileged access - stricter reviews, and on Watchtower. */ ?>
                <div class="form-group" id="asSensRow">
                    <label for="asSensitivity"><?php echo htmlspecialchars(t('access.service.sensitivity')); ?></label>
                    <select id="asSensitivity">
                        <?php foreach (['low', 'medium', 'high'] as $sv): ?>
                        <option value="<?php echo $sv; ?>"><?php echo htmlspecialchars(t('access.service.sensitivity_' . $sv)); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <small class="asv-hint"><?php echo htmlspecialchars(t('access.service.sensitivity_hint')); ?></small>
                </div>
                <?php /* Stage 4: an LMS policy the person accepts before the access is given. */ ?>
                <div class="form-group" id="asPolicyRow">
                    <label for="asPolicy"><?php echo htmlspecialchars(t('access.service.policy')); ?></label>
                    <select id="asPolicy"></select>
                    <small class="asv-hint"><?php echo htmlspecialchars(t('access.service.policy_hint')); ?></small>
                </div>
                <?php /* Stage 4: a Knowledge article on how to use it, linked on the portal's My access. */ ?>
                <div class="form-group" id="asKbRow">
                    <label><?php echo htmlspecialchars(t('access.service.article')); ?></label>
                    <div class="asv-pick" id="asKbPick"></div>
                    <small class="asv-hint"><?php echo htmlspecialchars(t('access.service.article_hint')); ?></small>
                </div>
                <div class="form-group">
                    <label class="asv-inline"><input type="checkbox" id="asActive"> <?php echo htmlspecialchars(t('forms.svc.f_active')); ?></label>
                    <small class="asv-hint"><?php echo htmlspecialchars(t('forms.svc.f_active_hint')); ?></small>
                </div>
    <div class="acc-editor-actions">
        <button type="button" class="btn btn-secondary" onclick="AccessServices.closeEdit()"><?php echo htmlspecialchars(t('common.cancel')); ?></button>
        <button type="button" class="btn btn-primary" id="asSaveBtn" onclick="AccessServices.save()"><?php echo htmlspecialchars(t('forms.settings.save')); ?></button>
    </div>
</div>
