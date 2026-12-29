<?php if (!defined('NM_EDITOR_SHELL')) { http_response_code(404); exit; } /* The Network Mapper editor's markup, shared by the editor and the portal map (discussion #503) - see network-mapper/diagram.php */ ?>

    <div class="nm-editor">
        <div class="nm-editor-bar">
            <div class="nm-editor-title-area">
                <a class="nm-back-btn" href="index.php"><?php echo htmlspecialchars(t('network-mapper.editor.back')); ?></a>
            </div>
            <div class="nm-editor-actions">
                <div class="nm-autosave-wrap" id="autosaveWrap">
                    <label class="nm-autosave-toggle" title="<?php echo htmlspecialchars(t('network-mapper.editor.autosave_title')); ?>">
                        <input type="checkbox" id="nmAutosaveToggle" onchange="NM.toggleAutosave(this.checked)">
                        <span class="nm-autosave-switch"></span>
                        <span><?php echo htmlspecialchars(t('network-mapper.editor.autosave')); ?></span>
                    </label>
                </div>
                <span class="nm-status" id="saveStatus"></span>
                <div class="nm-versions-wrap">
                    <button class="nm-btn secondary" id="pageBtn" onclick="NM.togglePageDropdown(event)" title="<?php echo htmlspecialchars(t('network-mapper.editor.page_btn_title')); ?>">
                        <span id="pageBtnLabel"><?php echo htmlspecialchars(t('network-mapper.editor.page_off')); ?></span>
                        <svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" style="margin-left: var(--space-1, 4px); vertical-align: -1px;"><polyline points="6 9 12 15 18 9"/></svg>
                    </button>
                    <div class="nm-versions-dropdown" id="pageDropdown" style="display:none;"></div>
                </div>
                <div class="nm-versions-wrap">   <?php /* GH #433: layers of the current page */ ?>
                    <button class="nm-btn secondary" id="layersBtn" onclick="NM.toggleLayersPanel(event)" title="<?php echo htmlspecialchars(t('network-mapper.layers.button_title')); ?>">
                        <?php echo htmlspecialchars(t('network-mapper.layers.button')); ?><span class="nm-layers-count" id="layersBtnCount">1</span>
                    </button>
                    <div class="nm-versions-dropdown nm-layers-dropdown" id="layersDropdown" style="display:none;"></div>
                </div>
                <div class="nm-versions-wrap">   <?php /* GH #433: Knowledge articles related to the diagram */ ?>
                    <button class="nm-btn secondary" id="articlesBtn" onclick="NM.toggleArticlesPanel(event)" title="<?php echo htmlspecialchars(t('network-mapper.kb.related_button_title')); ?>">
                        <?php echo htmlspecialchars(t('network-mapper.kb.related_button')); ?><span class="nm-layers-count" id="articlesBtnCount">0</span>
                    </button>
                    <div class="nm-versions-dropdown nm-layers-dropdown" id="articlesDropdown" style="display:none;"></div>
                </div>
                <div class="nm-zoom-group" role="group" aria-label="Zoom">
                    <button class="nm-btn secondary nm-zoom-btn" id="zoomOutBtn" onclick="NM.zoomOut()" title="<?php echo htmlspecialchars(t('network-mapper.editor.zoom_out')); ?>">&minus;</button>
                    <button class="nm-btn secondary nm-zoom-label" id="zoomLabel" onclick="NM.zoomReset()" title="<?php echo htmlspecialchars(t('network-mapper.editor.zoom_reset_title')); ?>">100%</button>
                    <button class="nm-btn secondary nm-zoom-btn" id="zoomInBtn" onclick="NM.zoomIn()" title="<?php echo htmlspecialchars(t('network-mapper.editor.zoom_in')); ?>">+</button>
                    <button class="nm-btn secondary nm-zoom-fit" id="zoomFitBtn" onclick="NM.zoomFit()" title="<?php echo htmlspecialchars(t('network-mapper.editor.zoom_fit_title')); ?>"><?php echo htmlspecialchars(t('network-mapper.editor.zoom_fit')); ?></button>
                </div>
                <button class="nm-btn secondary" id="brandingBtn" onclick="NM.openBrandingModal()" title="<?php echo htmlspecialchars(t('network-mapper.editor.branding_title')); ?>"><?php echo htmlspecialchars(t('network-mapper.editor.branding')); ?></button>
                <button class="nm-btn secondary" id="centreBtn" onclick="NM.centre()" title="<?php echo htmlspecialchars(t('network-mapper.editor.centre_title')); ?>"><?php echo htmlspecialchars(t('network-mapper.editor.centre')); ?></button>
                <div class="nm-export-group" role="group" aria-label="Export">
                    <button class="nm-btn secondary nm-export-btn" id="exportPngBtn" onclick="NM.exportMenu(event, 'png')" title="<?php echo htmlspecialchars(t('network-mapper.editor.export_png_title')); ?>"><?php echo htmlspecialchars(t('network-mapper.editor.export_png')); ?></button>
                    <button class="nm-btn secondary nm-export-btn" id="exportPdfBtn" onclick="NM.exportMenu(event, 'pdf')" title="<?php echo htmlspecialchars(t('network-mapper.editor.export_pdf_title')); ?>"><?php echo htmlspecialchars(t('network-mapper.editor.export_pdf')); ?></button>
                </div>
                <?php /* Discussion #503: the map's views on the self-service portal (assets/js/network-mapper-portal.js) */ ?>
                <button class="nm-btn secondary" id="portalBtn" onclick="NMPortal.open()" title="<?php echo htmlspecialchars(t('network-mapper.portal.button_title')); ?>"><?php echo htmlspecialchars(t('network-mapper.portal.button')); ?></button>
                <button class="nm-btn secondary" id="presentBtn" onclick="NM.enterPresent()" title="<?php echo htmlspecialchars(t('network-mapper.editor.present_title')); ?>"><?php echo htmlspecialchars(t('network-mapper.editor.present')); ?></button>
            </div>
        </div>

        <?php /* GH #433: the title lives on this row, not in the toolbar - with every action button
                 up there it was squeezed to "Impact: ..." on a normal laptop screen. */ ?>
        <div class="nm-meta-row">
            <h1 class="nm-editor-title" id="diagramTitle"><?php echo htmlspecialchars(t('network-mapper.editor.loading')); ?></h1>
            <span class="nm-version-pill" id="versionPill" style="display:none;"></span>
            <button type="button" class="nm-title-edit" id="titleEditBtn" style="display:none;" onclick="NM.openDetailsModal()" title="<?php echo htmlspecialchars(t('network-mapper.details.edit_title')); ?>"><?php echo htmlspecialchars(t('common.edit')); ?></button>
            <span class="nm-meta-details" id="metaRow" style="display:none;">
                <span><strong><?php echo htmlspecialchars(t('network-mapper.editor.meta_author')); ?></strong> <span id="metaAuthor">&mdash;</span></span>
                <span><strong><?php echo htmlspecialchars(t('network-mapper.editor.meta_created')); ?></strong> <span id="metaCreated">&mdash;</span></span>
                <span><strong><?php echo htmlspecialchars(t('network-mapper.editor.meta_updated')); ?></strong> <span id="metaUpdated">&mdash;</span></span>
            </span>
            <?php /* Save sits here, not in the toolbar, so the toolbar fits on one row (GH #433) */ ?>
            <div class="nm-meta-actions">
                <div class="nm-versions-wrap">
                    <button class="nm-btn secondary" id="versionsBtn" onclick="NM.toggleVersionsDropdown(event)" title="<?php echo htmlspecialchars(t('network-mapper.editor.versions_title')); ?>">
                        <?php echo htmlspecialchars(t('network-mapper.editor.versions')); ?>
                        <svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" style="margin-left: var(--space-1, 4px); vertical-align: -1px;"><polyline points="6 9 12 15 18 9"/></svg>
                    </button>
                    <div class="nm-versions-dropdown" id="versionsDropdown" style="display:none;"></div>
                </div>
                <button class="nm-btn secondary" id="saveVersionBtn" onclick="NM.openNewVersionModal()" title="<?php echo htmlspecialchars(t('network-mapper.editor.save_version_title')); ?>"><?php echo htmlspecialchars(t('network-mapper.editor.save_version')); ?></button>
                <button class="nm-btn" id="saveBtn" onclick="NM.save()" title="<?php echo htmlspecialchars(t('network-mapper.editor.save_title')); ?>"><?php echo htmlspecialchars(t('network-mapper.editor.save')); ?></button>
            </div>
        </div>

        <div class="nm-readonly-banner" id="readonlyBanner" style="display:none;">
            <span><strong><?php echo htmlspecialchars(t('network-mapper.editor.readonly_banner')); ?></strong><?php echo htmlspecialchars(t('network-mapper.editor.readonly_banner_rest')); ?></span>
            <a href="index.php"><?php echo htmlspecialchars(t('network-mapper.editor.readonly_back')); ?></a>
        </div>

        <div class="nm-canvas-wrap">
            <aside class="nm-palette">
                <?php /* GH #433: two tabs - the CMDB classes, and the shape library */ ?>
                <div class="nm-palette-header nm-palette-tabs" role="tablist">
                    <button type="button" class="nm-palette-tab active" data-tab="cmdb" role="tab" onclick="NM.setPaletteTab('cmdb')" title="<?php echo htmlspecialchars(t('network-mapper.editor.palette_hint')); ?>"><?php echo htmlspecialchars(t('network-mapper.editor.palette_title')); ?></button>
                    <button type="button" class="nm-palette-tab" data-tab="shapes" role="tab" onclick="NM.setPaletteTab('shapes')"><?php echo htmlspecialchars(t('network-mapper.shapes.tab')); ?></button>
                </div>
                <div class="nm-palette-body" id="paletteBody">
                    <div class="nm-palette-empty"><?php echo htmlspecialchars(t('network-mapper.editor.palette_loading')); ?></div>
                </div>
                <div class="nm-shape-palette" id="shapePalette" style="display:none;">
                    <input type="search" class="nm-shape-search" placeholder="<?php echo htmlspecialchars(t('network-mapper.shapes.search_ph')); ?>" oninput="NM.onShapeSearchInput(this.value)">
                    <div class="nm-shape-palette-body" id="shapePaletteBody"></div>
                </div>
            </aside>
            <?php /* GH #433: the canvas and, under it, the page tabs */ ?>
            <div class="nm-canvas-col">
            <div class="nm-canvas" id="canvas">
                <!-- Invisible spacer that drives the scrollable area when zoomed:
                     CSS `transform` doesn't affect layout, so without this the
                     canvas would only scroll over the unscaled content extent and
                     clip whatever zoom-in pushed off-screen. JS sets its size to
                     (BASE * zoom) on every zoom change. -->
                <div class="nm-canvas-spacer" id="canvasSpacer"></div>
                <!-- All zoomable content (nodes, SVG layer, brand strips, inline
                     label editor) is appended to .nm-canvas-inner so the
                     transform: scale() on it doesn't also scale the dot-grid
                     background painted by .nm-canvas itself. -->
                <div class="nm-canvas-inner" id="canvasInner">
                    <div class="nm-canvas-empty" id="canvasEmpty">
                        <h3><?php echo htmlspecialchars(t('network-mapper.editor.canvas_empty_heading')); ?></h3>
                        <p><?php echo htmlspecialchars(t('network-mapper.editor.canvas_empty_body')); ?></p>
                    </div>
                </div>
            </div>
            <div class="nm-page-tabs" id="pageTabs" role="tablist" aria-label="<?php echo htmlspecialchars(t('network-mapper.pages.bar_label')); ?>"></div>
            </div>
            <!-- Floating Exit pill in Present mode (hidden until .nm-editor.is-presenting) -->
            <button class="nm-present-exit" id="presentExitBtn" onclick="NM.exitPresent()" title="<?php echo htmlspecialchars(t('network-mapper.editor.present_exit_title')); ?>"><?php echo htmlspecialchars(t('network-mapper.editor.present_exit')); ?></button>
            <!-- Discussion #503: back to the map whose link opened this one (?from=) -->
            <button type="button" class="nm-present-exit nm-present-back" id="presentBackBtn" onclick="NM.presentBack()"><?php echo htmlspecialchars(t('network-mapper.maplink.back')); ?></button>
            <!-- Discussion #503: zoom while presenting (also the + - 0 keys) -->
            <div class="nm-present-zoom" role="group" aria-label="<?php echo htmlspecialchars(t('network-mapper.editor.present_zoom')); ?>">
                <!-- Discussion #503: show or hide layers while presenting - nothing is saved -->
                <button type="button" id="presentLayersBtn" class="nm-present-layers-btn" onclick="NM.togglePresentLayers()" aria-haspopup="true" aria-expanded="false" title="<?php echo htmlspecialchars(t('network-mapper.editor.present_layers_title')); ?>"><?php echo htmlspecialchars(t('network-mapper.editor.present_layers')); ?></button>
                <button type="button" onclick="NM.presentZoom(-1)" title="<?php echo htmlspecialchars(t('network-mapper.editor.present_zoom_out')); ?>" aria-label="<?php echo htmlspecialchars(t('network-mapper.editor.present_zoom_out')); ?>">&minus;</button>
                <button type="button" onclick="NM.presentZoom(0)" title="<?php echo htmlspecialchars(t('network-mapper.editor.present_fit_title')); ?>"><?php echo htmlspecialchars(t('network-mapper.editor.present_fit')); ?></button>
                <button type="button" onclick="NM.presentZoom(1)" title="<?php echo htmlspecialchars(t('network-mapper.editor.present_zoom_in')); ?>" aria-label="<?php echo htmlspecialchars(t('network-mapper.editor.present_zoom_in')); ?>">+</button>
            </div>
            <div class="nm-present-layers" id="presentLayers" role="dialog" aria-label="<?php echo htmlspecialchars(t('network-mapper.editor.present_layers')); ?>" hidden></div>
            <!-- Detail panel (slides in when a node is selected). Sits beside
                 the canvas inside the same wrap so it shrinks the canvas
                 rather than overlaying it — a chunk-D-only addition. -->
            <aside class="nm-detail-panel" id="nodeDetailPanel" aria-hidden="true">
                <div class="nm-detail-header">
                    <div class="nm-detail-title-area">
                        <div class="nm-detail-icon" id="ndIcon"></div>
                        <div class="nm-detail-title-text">
                            <h3 id="ndName"><?php echo htmlspecialchars(t('network-mapper.detail.node')); ?></h3>
                            <div class="nm-detail-subtitle" id="ndClass">&mdash;</div>
                        </div>
                    </div>
                    <button class="nm-detail-close" onclick="NM.closeDetail()" title="<?php echo htmlspecialchars(t('common.close')); ?>">&times;</button>
                </div>
                <?php /* GH #641: what the node looks like on the diagram, and what the CI is in the CMDB,
                         as two tabs (like the palette's) - one long panel mixed them. setDetailTab()
                         remembers the last one; the ids inside are unchanged, so nothing else moved. */ ?>
                <div class="nm-palette-tabs nm-detail-tabs" role="tablist">
                    <button type="button" class="nm-palette-tab nm-detail-tab active" data-dtab="diagram" role="tab" aria-selected="true" onclick="NM.setDetailTab('diagram')"><?php echo htmlspecialchars(t('network-mapper.detail.tab_diagram')); ?></button>
                    <button type="button" class="nm-palette-tab nm-detail-tab" data-dtab="cmdb" role="tab" aria-selected="false" onclick="NM.setDetailTab('cmdb')"><?php echo htmlspecialchars(t('network-mapper.detail.tab_cmdb')); ?></button>
                </div>
                <div class="nm-detail-body">
                    <div class="nm-detail-pane" data-dpane="diagram">
                        <div class="nm-detail-section">
                            <div class="nm-detail-field">
                                <span class="nm-detail-label"><?php echo htmlspecialchars(t('network-mapper.detail.icon')); ?></span>
                                <span class="nm-detail-value nm-detail-icon-row">
                                    <span class="nm-detail-icon-preview" id="ndIconPreview"></span>
                                    <button class="nm-detail-icon-btn" id="ndIconChangeBtn" onclick="NM.openIconPicker()" title="<?php echo htmlspecialchars(t('network-mapper.detail.icon_change_title')); ?>"><?php echo htmlspecialchars(t('network-mapper.detail.icon_change')); ?></button>
                                    <button class="nm-detail-icon-btn nm-detail-icon-reset" id="ndIconResetBtn" onclick="NM.resetIconOverride()" title="<?php echo htmlspecialchars(t('network-mapper.detail.icon_reset_title')); ?>" style="display:none;"><?php echo htmlspecialchars(t('network-mapper.detail.icon_reset')); ?></button>
                                </span>
                            </div>
                            <?php /* GH #433: the node's own colour, icon size and box size */ ?>
                            <div class="nm-detail-field">
                                <span class="nm-detail-label"><?php echo htmlspecialchars(t('network-mapper.detail.colour')); ?></span>
                                <span class="nm-detail-value nm-swatches" id="ndColours"></span>
                            </div>
                            <div class="nm-detail-field">
                                <span class="nm-detail-label"><?php echo htmlspecialchars(t('network-mapper.detail.icon_size')); ?></span>
                                <span class="nm-detail-value"><span class="nm-seg" id="ndIconSize"></span></span>
                            </div>
                            <!-- Discussion #503: where the name goes - under the icon, moved (with a line), or hidden -->
                            <div class="nm-detail-field">
                                <span class="nm-detail-label"><?php echo htmlspecialchars(t('network-mapper.detail.label_pos')); ?></span>
                                <span class="nm-detail-value"><span class="nm-seg" id="ndLabelPos"></span>
                                    <span class="nm-detail-hint" id="ndLabelHint"><?php echo htmlspecialchars(t('network-mapper.detail.label_moved_hint')); ?></span></span>
                            </div>
                            <div class="nm-detail-field">
                                <span class="nm-detail-label"><?php echo htmlspecialchars(t('network-mapper.detail.box')); ?></span>
                                <span class="nm-detail-value nm-detail-icon-row">
                                    <span id="ndBoxSize"></span>
                                    <button class="nm-detail-icon-btn nm-detail-icon-reset" id="ndBoxReset" onclick="NM.resetBoxSize()" title="<?php echo htmlspecialchars(t('network-mapper.detail.box_reset_title')); ?>" style="display:none;"><?php echo htmlspecialchars(t('network-mapper.detail.icon_reset')); ?></button>
                                </span>
                            </div>
                            <div class="nm-detail-hint" id="ndBoxHint"><?php echo htmlspecialchars(t('network-mapper.detail.box_hint')); ?></div>
                            <div class="nm-detail-field">   <?php /* GH #433 */ ?>
                                <span class="nm-detail-label"><?php echo htmlspecialchars(t('network-mapper.layers.field')); ?></span>
                                <span class="nm-detail-value" id="ndLayer"></span>
                            </div>
                            <div class="nm-detail-field">   <?php /* GH #433: a linked Knowledge article */ ?>
                                <span class="nm-detail-label"><?php echo htmlspecialchars(t('network-mapper.kb.field')); ?></span>
                                <span class="nm-detail-value nm-kb-field" id="ndArticle"></span>
                            </div>
                            <!-- Discussion #503: clicking it while presenting opens another map -->
                            <div class="nm-detail-field">
                                <span class="nm-detail-label"><?php echo htmlspecialchars(t('network-mapper.maplink.field')); ?></span>
                                <span class="nm-detail-value nm-kb-field" id="ndMapLink"></span>
                            </div>
                        </div>
                        <div class="nm-detail-section" id="ndStyle"></div>   <?php /* GH #433: filled by renderNodeStyleEditor() */ ?>
                    </div>
                    <div class="nm-detail-pane" data-dpane="cmdb" hidden>
                        <div class="nm-detail-section">
                            <div class="nm-detail-field"><span class="nm-detail-label"><?php echo htmlspecialchars(t('network-mapper.detail.class')); ?></span><span class="nm-detail-value" id="ndClassValue">&mdash;</span></div>
                            <div class="nm-detail-field" id="ndPlannedRow" style="display:none;"><span class="nm-detail-label"><?php echo htmlspecialchars(t('network-mapper.detail.status')); ?></span><span class="nm-detail-value"><span class="nm-detail-planned-pill"><?php echo htmlspecialchars(t('network-mapper.detail.planned_pill')); ?></span> <?php echo htmlspecialchars(t('network-mapper.detail.planned_future')); ?></span></div>
                            <?php if ($nmCmdb): // GH #217 ?>
                            <div class="nm-detail-field"><span class="nm-detail-label"><?php echo htmlspecialchars(t('network-mapper.detail.cmdb')); ?></span><span class="nm-detail-value"><a id="ndCmdbLink" href="#" target="_blank"><?php echo htmlspecialchars(t('network-mapper.detail.cmdb_open')); ?></a></span></div>
                            <?php endif; ?>
                        </div>
                        <div class="nm-detail-section" id="ndPropertiesSection" style="display:none;">
                            <div class="nm-detail-section-header"><?php echo htmlspecialchars(t('network-mapper.detail.properties')); ?> <span class="nm-detail-section-sub"><?php echo htmlspecialchars(t('network-mapper.detail.properties_from')); ?></span></div>
                            <div id="ndProperties"></div>
                        </div>
                    </div>
                </div>
                <!-- Sticky footer: stays pinned at the bottom of the panel so the
                     primary action is always reachable no matter how many CMDB
                     properties scroll above. Sits outside .nm-detail-body so
                     the body's overflow-y: auto only scrolls the content. -->
                <div class="nm-detail-footer">
                    <?php if ($nmCmdb): // GH #217: related objects come from the CMDB ?>
                    <button class="nm-btn" id="ndAddRelatedBtn" onclick="NM.openRelatedModal()"><?php echo htmlspecialchars(t('network-mapper.detail.add_related')); ?></button>
                    <?php endif; ?>
                </div>
            </aside>
            <?php /* GH #433: the Format panel for a selected shape (same frame as the node panel) */ ?>
            <aside class="nm-detail-panel nm-format-panel" id="shapeFormatPanel" aria-hidden="true">
                <div class="nm-detail-header">
                    <div class="nm-detail-title-area">
                        <div class="nm-detail-icon" id="spIcon"></div>
                        <div class="nm-detail-title-text">
                            <h3 id="spName"><?php echo htmlspecialchars(t('network-mapper.shapes.panel_title')); ?></h3>
                            <div class="nm-detail-subtitle"><?php echo htmlspecialchars(t('network-mapper.shapes.panel_sub')); ?></div>
                        </div>
                    </div>
                    <button class="nm-detail-close" onclick="NM.closeShapePanel()" title="<?php echo htmlspecialchars(t('common.close')); ?>">&times;</button>
                </div>
                <div class="nm-detail-body" id="spBody"></div>
            </aside>
        </div>
    </div>

    <!-- CMDB object picker (opened on drop) -->
    <div class="nm-modal-overlay" id="objectPickerModal">
        <div class="nm-modal">
            <div class="nm-modal-header">
                <?php echo htmlspecialchars(t('network-mapper.picker.title_prefix')); ?><span id="pickerClassLabel"><?php echo htmlspecialchars(t('network-mapper.picker.title_default')); ?></span><?php echo htmlspecialchars(t('network-mapper.picker.title_suffix')); ?>
            </div>
            <div class="nm-modal-body">
                <div class="nm-picker-search-wrap">
                    <input type="text" class="nm-picker-search" id="pickerSearch" placeholder="<?php echo htmlspecialchars(t('network-mapper.picker.search_ph')); ?>" oninput="NM.onPickerSearchInput(this.value)" onkeydown="NM.onPickerKeyDown(event)">
                </div>
                <div class="nm-picker-results" id="pickerResults"></div>
            </div>
            <div class="nm-modal-actions">
                <button class="nm-btn secondary" onclick="NM.closeObjectPicker()"><?php echo htmlspecialchars(t('common.cancel')); ?></button>
            </div>
        </div>
    </div>

    <!-- GH #433: link a node or shape (or the diagram) to a Knowledge article -->
    <div class="nm-modal-overlay" id="articlePickerModal">
        <div class="nm-modal">
            <div class="nm-modal-header"><?php echo htmlspecialchars(t('network-mapper.kb.picker_title')); ?></div>
            <div class="nm-modal-body">
                <div class="nm-picker-search-wrap">
                    <input type="text" class="nm-picker-search" id="articleSearch" placeholder="<?php echo htmlspecialchars(t('network-mapper.kb.search_ph')); ?>" oninput="NM.onArticleSearchInput(this.value)" onkeydown="if (event.key === 'Escape') NM.closeArticlePicker()">
                </div>
                <div class="nm-picker-results" id="articleResults"></div>
            </div>
            <div class="nm-modal-actions">
                <button class="nm-btn secondary" onclick="NM.closeArticlePicker()"><?php echo htmlspecialchars(t('common.cancel')); ?></button>
            </div>
        </div>
    </div>

    <!-- Discussion #434: a background picture for the page -->
    <div class="nm-modal-overlay" id="bgModal">
        <div class="nm-modal nm-modal-wide">
            <div class="nm-modal-header"><?php echo htmlspecialchars(t('network-mapper.background.title')); ?></div>
            <div class="nm-modal-body">
                <p class="nm-bg-intro"><?php echo htmlspecialchars(t('network-mapper.background.intro')); ?></p>
                <div class="nm-bg-block">
                    <span class="nm-bg-label"><?php echo htmlspecialchars(t('network-mapper.background.upload')); ?></span>
                    <input type="file" id="bgFile" accept="image/png,image/jpeg,image/gif,image/webp,image/svg+xml,.svg,application/pdf,.pdf" style="display:none" onchange="NM.onBackgroundFile(this)">
                    <button type="button" class="nm-btn secondary" onclick="document.getElementById('bgFile').click()"><?php echo htmlspecialchars(t('network-mapper.background.choose_file')); ?></button>
                    <div class="nm-bg-hint"><?php echo htmlspecialchars(t('network-mapper.background.upload_hint')); ?></div>
                    <div class="nm-bg-pdf" id="bgPdfRow">
                        <label for="bgPdfPage"><?php echo htmlspecialchars(t('network-mapper.background.pdf_page')); ?></label>
                        <input type="number" id="bgPdfPage" min="1" value="1">
                        <span id="bgPdfCount"></span>
                        <button type="button" class="nm-btn" onclick="NM.useBackgroundPdfPage()"><?php echo htmlspecialchars(t('network-mapper.background.use_page')); ?></button>
                    </div>
                    <div class="nm-bg-status" id="bgStatus" aria-live="polite"></div>
                </div>
                <div class="nm-bg-block">
                    <span class="nm-bg-label"><?php echo htmlspecialchars(t('network-mapper.background.or_pick')); ?></span>
                    <div class="nm-bg-grid" id="bgGrid"></div>
                </div>
            </div>
            <div class="nm-modal-actions">
                <button class="nm-btn secondary" onclick="NM.closeBackground()"><?php echo htmlspecialchars(t('common.cancel')); ?></button>
            </div>
        </div>
    </div>

    <!-- Per-node icon picker modal (opened from the detail panel) -->
    <div class="nm-modal-overlay" id="iconPickerModal">
        <div class="nm-modal nm-modal-wide">
            <div class="nm-modal-header">
                <?php echo htmlspecialchars(t('network-mapper.iconpicker.title', ['name' => ''])); ?><span id="ipNodeName">&hellip;</span>
            </div>
            <div class="nm-modal-body">
                <div class="nm-ip-search-wrap">
                    <input type="text" class="nm-ip-search" id="ipSearch" placeholder="<?php echo htmlspecialchars(t('network-mapper.iconpicker.search_ph')); ?>" oninput="NM.onIconSearchInput(this.value)">
                </div>
                <div class="nm-ip-grid" id="ipGrid"></div>
            </div>
            <div class="nm-modal-actions">
                <button class="nm-btn secondary" onclick="NM.closeIconPicker()"><?php echo htmlspecialchars(t('common.cancel')); ?></button>
            </div>
        </div>
    </div>

    <!-- Add-related-objects modal (opened from the node detail panel) -->
    <div class="nm-modal-overlay" id="relatedObjectsModal">
        <div class="nm-modal nm-modal-wide">
            <div class="nm-modal-header">
                <?php echo htmlspecialchars(t('network-mapper.related.title', ['name' => ''])); ?><span id="rmSourceName">&hellip;</span>
            </div>
            <div class="nm-modal-body">
                <p class="nm-rm-intro">
                    <?php echo htmlspecialchars(t('network-mapper.related.intro')); ?>
                </p>
                <div class="nm-rm-results" id="rmResults">
                    <div class="nm-rm-loading"><?php echo htmlspecialchars(t('network-mapper.related.loading')); ?></div>
                </div>
            </div>
            <div class="nm-modal-actions">
                <button class="nm-btn secondary" onclick="NM.closeRelatedModal()"><?php echo htmlspecialchars(t('common.cancel')); ?></button>
                <button class="nm-btn" id="rmAddBtn" onclick="NM.commitRelatedSelections()" disabled><?php echo htmlspecialchars(t('network-mapper.related.add')); ?></button>
            </div>
        </div>
    </div>

    <!-- Save as new version modal -->
    <div class="nm-modal-overlay" id="brandingModal">
        <div class="nm-modal nm-modal-wide">
            <div class="nm-modal-header"><?php echo htmlspecialchars(t('network-mapper.branding.title')); ?></div>
            <div class="nm-modal-body">
                <p style="font-size:var(--font-size-md, 13px);color:#6b7280;margin:0 0 var(--space-3, 12px) 0;line-height:1.5;">
                    <?php echo t('network-mapper.branding.intro'); ?>
                </p>
                <div class="nm-brand-grid">
                    <div></div>
                    <div class="col-head"><?php echo htmlspecialchars(t('network-mapper.branding.col_left')); ?></div>
                    <div class="col-head"><?php echo htmlspecialchars(t('network-mapper.branding.col_center')); ?></div>
                    <div class="col-head"><?php echo htmlspecialchars(t('network-mapper.branding.col_right')); ?></div>

                    <div class="row-label"><?php echo htmlspecialchars(t('network-mapper.branding.row_header')); ?></div>
                    <input type="text" id="bmHeaderLeft" maxlength="200">
                    <input type="text" id="bmHeaderCenter" maxlength="200">
                    <input type="text" id="bmHeaderRight" maxlength="200">

                    <div class="row-label"><?php echo htmlspecialchars(t('network-mapper.branding.row_footer')); ?></div>
                    <input type="text" id="bmFooterLeft" maxlength="200">
                    <input type="text" id="bmFooterCenter" maxlength="200">
                    <input type="text" id="bmFooterRight" maxlength="200">
                </div>
                <div class="nm-brand-tokens">
                    <strong><?php echo htmlspecialchars(t('network-mapper.branding.tokens_label')); ?></strong><?php echo htmlspecialchars(t('network-mapper.branding.tokens_intro')); ?>
                    <code>{{logo}}</code> &middot; <code>{{title}}</code> &middot; <code>{{author}}</code> &middot; <code>{{version}}</code> &middot; <code>{{modified}}</code>.
                    <?php echo t('network-mapper.branding.tokens_note'); ?>
                </div>
            </div>
            <div class="nm-modal-actions">
                <button class="nm-btn secondary" onclick="NM.resetBrandingOverrides()" title="<?php echo htmlspecialchars(t('network-mapper.branding.reset_title')); ?>"><?php echo htmlspecialchars(t('network-mapper.branding.reset')); ?></button>
                <button class="nm-btn secondary" onclick="NM.closeBrandingModal()"><?php echo htmlspecialchars(t('common.cancel')); ?></button>
                <button class="nm-btn" onclick="NM.commitBrandingOverrides()"><?php echo htmlspecialchars(t('common.save')); ?></button>
            </div>
        </div>
    </div>

    <?php /* Discussion #503: Portal views - drawn by assets/js/network-mapper-portal.js */ ?>
    <div class="nm-modal-overlay" id="portalModal">
        <div class="nm-modal nm-modal-wide nm-pv-modal" role="dialog" aria-labelledby="pvTitle">
            <div class="nm-modal-header" id="pvTitle"><?php echo htmlspecialchars(t('network-mapper.portal.title')); ?></div>
            <div class="nm-modal-body" id="pvBody"></div>
            <div class="nm-modal-actions" id="pvActions"></div>
        </div>
    </div>

    <div class="nm-modal-overlay" id="newVersionModal">
        <div class="nm-modal">
            <div class="nm-modal-header"><?php echo htmlspecialchars(t('network-mapper.newversion.title')); ?></div>
            <div class="nm-modal-body">
                <p style="font-size:var(--font-size-md, 13px);color:#6b7280;margin:0 0 var(--space-4, 16px) 0;line-height:1.5;">
                    <?php echo htmlspecialchars(t('network-mapper.newversion.intro')); ?>
                </p>
                <div class="nm-form-group">
                    <label for="nvTitle"><?php echo htmlspecialchars(t('network-mapper.newversion.field_title')); ?></label>
                    <input type="text" id="nvTitle" maxlength="255">
                </div>
                <div class="nm-form-group">
                    <label for="nvDescription"><?php echo htmlspecialchars(t('network-mapper.newversion.field_description')); ?></label>
                    <textarea id="nvDescription" maxlength="2000"></textarea>
                </div>
                <div class="nm-form-group">
                    <label for="nvVersionLabel"><?php echo htmlspecialchars(t('network-mapper.newversion.field_version')); ?></label>
                    <input type="text" id="nvVersionLabel" maxlength="50" placeholder="<?php echo htmlspecialchars(t('network-mapper.newversion.field_version_ph')); ?>">
                    <small><?php echo htmlspecialchars(t('network-mapper.newversion.field_version_help')); ?></small>
                </div>
            </div>
            <div class="nm-modal-actions">
                <button class="nm-btn secondary" onclick="NM.closeNewVersionModal()"><?php echo htmlspecialchars(t('common.cancel')); ?></button>
                <button class="nm-btn" id="nvCreateBtn" onclick="NM.createNewVersion()"><?php echo htmlspecialchars(t('network-mapper.newversion.create')); ?></button>
            </div>
        </div>
    </div>

    <?php /* GH #433: icon libraries from icons.diagrams.net - browse, preview, import */ ?>
    <div class="nm-modal-overlay" id="iconLibModal">
        <div class="nm-modal nm-lib-modal" role="dialog" aria-labelledby="iconLibTitle">
            <div class="nm-modal-header">
                <span id="iconLibTitle"><?php echo htmlspecialchars(t('network-mapper.iconlib.title')); ?></span>
                <span class="nm-lib-sub"><?php echo htmlspecialchars(t('network-mapper.iconlib.from')); ?></span>
                <button type="button" class="nm-lib-close" onclick="NM.closeLibraryBrowser()" title="<?php echo htmlspecialchars(t('common.close')); ?>">&times;</button>
            </div>
            <div class="nm-lib-body">
                <div class="nm-lib-side">
                    <input type="search" class="nm-shape-search" id="libSearch" placeholder="<?php echo htmlspecialchars(t('network-mapper.iconlib.search_sets')); ?>" oninput="NM.onLibSearchInput(this.value)">
                    <span class="nm-seg" id="libFilter">
                        <button type="button" data-value="all" class="active" onclick="NM.setLibFilter('all')"><?php echo htmlspecialchars(t('network-mapper.iconlib.filter_all')); ?></button>
                        <button type="button" data-value="vendor" onclick="NM.setLibFilter('vendor')"><?php echo htmlspecialchars(t('network-mapper.iconlib.filter_vendor')); ?></button>
                        <button type="button" data-value="imported" onclick="NM.setLibFilter('imported')"><?php echo htmlspecialchars(t('network-mapper.iconlib.filter_imported')); ?></button>
                    </span>
                    <div class="nm-lib-list" id="libList"></div>
                </div>
                <div class="nm-lib-main" id="libMain">
                    <div class="nm-lib-placeholder"><?php echo htmlspecialchars(t('network-mapper.iconlib.pick')); ?></div>
                </div>
            </div>
            <div class="nm-lib-foot"><?php echo htmlspecialchars(t('network-mapper.iconlib.licence_note')); ?></div>
        </div>
    </div>

    <?php /* GH #433: change the current version's title and description */ ?>
    <div class="nm-modal-overlay" id="detailsModal">
        <div class="nm-modal">
            <div class="nm-modal-header"><?php echo htmlspecialchars(t('network-mapper.details.title')); ?></div>
            <div class="nm-modal-body">
                <div class="nm-form-group">
                    <label for="dtTitle"><?php echo htmlspecialchars(t('network-mapper.newversion.field_title')); ?></label>
                    <input type="text" id="dtTitle" maxlength="255">
                </div>
                <div class="nm-form-group">
                    <label for="dtDescription"><?php echo htmlspecialchars(t('network-mapper.newversion.field_description')); ?></label>
                    <textarea id="dtDescription" maxlength="2000"></textarea>
                </div>
            </div>
            <div class="nm-modal-actions">
                <button class="nm-btn secondary" onclick="NM.closeDetailsModal()"><?php echo htmlspecialchars(t('common.cancel')); ?></button>
                <button class="nm-btn" id="dtSaveBtn" onclick="NM.saveDetails()"><?php echo htmlspecialchars(t('common.save')); ?></button>
            </div>
        </div>
    </div>

    <!-- Vendor: PNG/PDF export. html2canvas rasterises the diagram canvas;
         the shared PDF writer wraps the rasterised image into a paper-sized PDF.
         Loaded eagerly because the editor is a heavy page already and lazy
         loading adds complexity for marginal gain. -->
