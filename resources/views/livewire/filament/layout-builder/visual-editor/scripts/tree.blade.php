{{-- format-ignore-start --}}
{{-- Structure tree: search, keyboard handling and drawer. Members of the object returned by window.capellLayoutBuilderVisualEditor, included by visual-editor.blade.php. --}}
            markSelectedTreeNode() {
                this.$el.querySelectorAll('[data-layout-builder-tree-node]').forEach((node) => {
                    const row = node.matches('.layout-builder-tree-row')
                        ? node
                        : node.querySelector(':scope > .layout-builder-tree-row');

                    row?.classList.toggle(
                        'layout-builder-tree-row-selected',
                        node.dataset.layoutBuilderTreeNode === this.selectedNode,
                    );
                });
            },
            normalizedTreeSearch() {
                return this.search.trim().toLowerCase();
            },
            treeSearchActive() {
                return this.normalizedTreeSearch() !== '';
            },
            treeItemMatches(element) {
                const term = this.normalizedTreeSearch();

                if (!term) return true;

                return (element.dataset.layoutBuilderTreeSearch || '').toLowerCase().includes(term);
            },
            containerHasMatchingChild(element) {
                if (!this.treeSearchActive()) return false;

                return [...element.querySelectorAll('[data-layout-builder-tree-widget]')].some((widget) =>
                    this.treeItemMatches(widget),
                );
            },
            containerMatches(element) {
                if (!this.treeSearchActive()) return true;

                return this.treeItemMatches(element) || this.containerHasMatchingChild(element);
            },
            widgetMatches(element) {
                return !this.treeSearchActive() || this.treeItemMatches(element);
            },
            treeSearchScope() {
                return this.$el.closest('.layout-builder-visual-editor') || this.$el;
            },
            treeSearchResultCount() {
                if (!this.treeSearchActive()) return 0;

                const scope = this.treeSearchScope();
                const nodes = new Set();

                [...scope.querySelectorAll('[data-layout-builder-tree-container]')]
                    .filter((container) => this.treeItemMatches(container))
                    .forEach((container) => nodes.add(container.dataset.layoutBuilderTreeNode));
                [...scope.querySelectorAll('[data-layout-builder-tree-widget]')]
                    .filter((widget) => this.treeItemMatches(widget))
                    .forEach((widget) => nodes.add(widget.dataset.layoutBuilderTreeNode));

                return nodes.size;
            },
            treeSearchResultLabel() {
                const count = this.treeSearchResultCount();

                return count === 1
                    ? this.actionLabels.treeSearchResult
                    : (this.actionLabels.treeSearchResults || '').replace(':count', count);
            },
            hasTreeSearchResults() {
                return !this.treeSearchActive() || this.treeSearchResultCount() > 0;
            },
            clearTreeSearch() {
                this.search = '';
                this.$nextTick(() => this.$refs.treeSearchInput?.focus());
            },
            treeContainerOpen(open, element) {
                return this.treeSearchActive() ? this.containerMatches(element) : open;
            },
            handleTreeKeydown(event, item) {
                if (! event || ! item) return;
                // A widget's row stands inside its area's, and has answered this key already.
                if (event.defaultPrevented) return;

                const visibleNodes = (scope, selector = '[role="treeitem"]') => [...scope.querySelectorAll(selector)]
                    .filter((node) => node.offsetParent !== null);
                const items = visibleNodes(this.treeSearchScope());
                const index = items.indexOf(item);
                const focusItem = (target) => {
                    target?.focus();
                    event.preventDefault();
                };

                if (event.key === 'ArrowDown') {
                    focusItem(items[index + 1]);
                    return;
                }

                if (event.key === 'ArrowUp') {
                    focusItem(items[index - 1]);
                    return;
                }

                if (event.key === 'Home') {
                    focusItem(items[0]);
                    return;
                }

                if (event.key === 'End') {
                    focusItem(items.at(-1));
                    return;
                }

                const container = item.matches('[data-layout-builder-tree-container]')
                    ? item
                    : item.closest('[data-layout-builder-tree-container]');

                if (event.key === 'ArrowRight' && container) {
                    const widgets = container.querySelector('.layout-builder-tree-widgets');

                    if (widgets?.hidden) {
                        container.querySelector('.layout-builder-tree-chevron')?.click();
                    } else {
                        visibleNodes(container, '[data-layout-builder-tree-widget]')[0]?.focus();
                    }

                    event.preventDefault();
                    return;
                }

                if (event.key === 'ArrowLeft' && container === item && !container.querySelector('.layout-builder-tree-widgets')?.hidden) {
                    container.querySelector('.layout-builder-tree-chevron')?.click();
                    event.preventDefault();
                    return;
                }

                if (event.key === 'ArrowLeft' && container && item !== container) {
                    container.focus();
                    event.preventDefault();
                    return;
                }

                if (['Enter', ' '].includes(event.key)) {
                    const trigger = item.matches('[data-layout-builder-tree-container]')
                        ? item.querySelector('.layout-builder-tree-row-container')
                        : item;
                    trigger?.click();
                    event.preventDefault();
                }
            },
            openTree(trigger = null) {
                this.treeReturnFocus = trigger instanceof HTMLElement ? trigger : document.activeElement;
                this.treeOpen = true;
                this.$nextTick(() => this.$refs.treeDrawer?.focus());
            },
            closeTree(restoreFocus = true) {
                this.treeOpen = false;
                if (!restoreFocus) return;

                this.$nextTick(() => {
                    const target = this.treeReturnFocus?.isConnected
                        ? this.treeReturnFocus
                        : this.toolbarButton(this.$refs.treeToggle);
                    target?.focus();
                });
            },
            // Closed until somebody opens it. Their choice stays in this browser, and on the root element where storage is
            // unavailable, because a request that draws the editor again starts this component again.
            readStructureOpen() {
                try {
                    const stored = window.localStorage?.getItem(this.structureStorageKey);

                    if (stored) return stored === 'open';
                } catch (error) {
                    // Fall through to what this visit remembers.
                }

                return this.editorRoot?.clbStructureOpen === true;
            },
            toggleTreeCollapsed() {
                this.treeCollapsed = !this.treeCollapsed;
                if (this.editorRoot) this.editorRoot.clbStructureOpen = !this.treeCollapsed;

                try {
                    window.localStorage?.setItem(this.structureStorageKey, this.treeCollapsed ? 'closed' : 'open');
                } catch (error) {
                    // Storage can be unavailable in private windows; the choice then lasts for this visit only.
                }
            },
            selectFromTree(node, callback) {
                this.inspectorReturnFocus = this.toolbarButton(this.$refs.treeToggle);
                this.selectNode(node, callback);

                if (this.compactPanels) this.closeTree(false);
            },
            scrollSelectedTreeNodeIntoView() {
                if (!this.selectedNode) return;

                const panel = this.$refs.treePanel;
                const node = panel?.querySelector(`[data-layout-builder-tree-node="${this.selectedNode}"]`);

                if (!panel || !node) return;

                const panelRect = panel.getBoundingClientRect();
                const nodeRect = node.getBoundingClientRect();

                if (nodeRect.top < panelRect.top) {
                    panel.scrollTop -= panelRect.top - nodeRect.top + 12;
                } else if (nodeRect.bottom > panelRect.bottom) {
                    panel.scrollTop += nodeRect.bottom - panelRect.bottom + 12;
                }
            },
{{-- format-ignore-end --}}
