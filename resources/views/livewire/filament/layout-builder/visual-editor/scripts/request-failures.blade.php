{{-- format-ignore-start --}}
{{-- Request failures: tell the editor when a Livewire request fails, so no edit is lost silently. Members of the object returned by window.capellLayoutBuilderVisualEditor, included by visual-editor.blade.php. --}}
            requestFailureKind(status) {
                if (status === 419) return 'sessionExpired';
                if (status === 401) return 'sessionExpired';
                if (status === 403) return 'forbidden';
                if (status === 422) return null;
                if (!status || status === 503 || status === 0) return 'unreachable';

                return status >= 500 ? 'serverError' : 'rejected';
            },
            handleRequestFailure(failure) {
                this.endSavePress();

                const kind = this.requestFailureKind(failure?.status);
                const labels = this.actionLabels.requestFailures || {};
                const message = labels[kind];

                if (!kind || !message) return;

                // Livewire would otherwise show its own unexplained error dialog.
                failure.preventDefault?.();
                this.showRequestFailure(kind, message);
            },
            showRequestFailure(kind, message) {
                const Notification = window.FilamentNotification;

                if (!Notification) {
                    window.alert(`${message.title}\n\n${message.body}`);

                    return;
                }

                const notification = new Notification()
                    .id(`layout-builder-request-failure-${kind}`)
                    .title(message.title)
                    .body(message.body)
                    .danger()
                    .persistent();

                if (kind === 'sessionExpired' && window.FilamentNotificationAction && message.action) {
                    notification.actions([
                        new window.FilamentNotificationAction('reload-to-sign-in')
                            .label(message.action)
                            .button()
                            .url(window.location.href),
                    ]);
                }

                notification.send();
            },
            installRequestFailureHook() {
                if (!window.Livewire?.hook) return;

                this.removeRequestFailureHook = window.Livewire.hook('request', ({ fail }) => {
                    fail((failure) => this.handleRequestFailure(failure));
                });
            },
{{-- format-ignore-end --}}
