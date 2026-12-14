<!-- Floating Bulk Action Bar -->
<div id="floatingActionBar" class="floating-action-bar" inert>
    <div class="floating-action-surface">
        <div class="floating-action-primary">
            <span id="selectedTargetsCount" class="floating-counter" role="status">0개 선택됨</span>
            <div id="floatingOperations" class="floating-action-group" aria-label="빠른 작업">
                <button class="floating-btn" onclick="openConfirmModal('recheck')"> <svg class="svg-icon" style="width:14px; height:14px;" viewBox="0 0 24 24"><polyline points="23 4 23 10 17 10"></polyline><polyline points="1 20 1 14 7 14"></polyline><path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"></path></svg> <span>즉시 재점검</span> </button>
                <button type="button" id="floatingAddComment" class="floating-btn" hidden onclick="openConfirmModal('add_comment')"><svg aria-hidden="true" class="svg-icon" width="14" height="14" viewBox="0 0 24 24"><path d="M20 15a2 2 0 0 1-2 2H9l-5 4V5a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2zM8 8h8M8 12h5"/></svg><span>메모 남기기</span></button>
                <button class="floating-btn" onclick="openConfirmModal('schedule_downtime')"> <svg class="svg-icon" style="width:14px; height:14px;" viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg> <span>다운타임 예약</span> </button>
                <button type="button" id="floatingCancelServiceDowntime" class="floating-btn floating-btn-danger" hidden onclick="cancelSelectedSchedules()"><svg aria-hidden="true" class="svg-icon" style="width:14px; height:14px;" viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg><span>다운타임 해제</span></button>
            </div>
            <div id="floatingRecordActions" class="floating-action-group" aria-label="다운타임 및 메모 관리" hidden>
                <button type="button" id="floatingCancelRecords" class="floating-btn floating-btn-danger" onclick="removeSelectedDowntimeRows('downtime')"><svg aria-hidden="true" class="svg-icon" style="width:14px; height:14px;" viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg><span>다운타임 해제</span></button>
                <button type="button" id="floatingDeleteComments" class="floating-btn floating-btn-danger" onclick="removeSelectedDowntimeRows('comment')">메모 삭제</button>
            </div>
            <details id="floatingSettings" hidden onkeydown="if (event.key === 'Escape' &amp;&amp; !this.hasAttribute('data-direct') &amp;&amp; this.open) { this.open = false; this.querySelector('summary').focus(); event.stopPropagation(); }">
                <summary class="floating-btn">
                    <svg class="svg-icon" aria-hidden="true" width="14" height="14" viewBox="0 0 24 24"><path d="M4 6h16M4 12h16M4 18h16M8 3v6m7 0v6m-5 0v6"/></svg>
                    <span>설정</span><span aria-hidden="true">▾</span>
                </summary>
                <div id="floatingConfigActions" class="floating-action-group" aria-label="설정 작업" hidden>
                    <button type="button" id="floatingEditConfig" class="floating-btn" onclick="editSelectedConfig()">설정 편집</button>
                    <button type="button" class="floating-btn floating-btn-danger" onclick="deleteSelectedConfig()">설정 삭제</button>
                </div>
            </details>
        </div>
        <div class="floating-action-footer">
            <div data-monitoring-actions class="floating-action-group" aria-label="알람 및 점검">
                <button id="floatingBtnDisableNotif" class="floating-btn floating-btn-danger" onclick="openConfirmModal('disable_notifications')"> <svg class="svg-icon" style="width:14px; height:14px;" viewBox="0 0 24 24"><path d="M13.73 21a2 2 0 0 1-3.46 0"></path><path d="M18.63 13A17.89 17.89 0 0 1 18 8"></path><path d="M6.26 6.26A5.86 5.86 0 0 0 6 8c0 7-3 9-3 9h14"></path><path d="M18 8a6 6 0 0 0-9.33-5"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg> <span>알람 끄기</span> </button>
                <button id="floatingBtnEnableNotif" class="floating-btn" onclick="openConfirmModal('enable_notifications')"> <svg class="svg-icon" style="width:14px; height:14px;" viewBox="0 0 24 24"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path><path d="M13.73 21a2 2 0 0 1-3.46 0"></path></svg> <span>알람 켜기</span> </button>
                <button id="floatingBtnDisableCheck" class="floating-btn floating-btn-danger" onclick="openConfirmModal('disable_check')"> <svg class="svg-icon" style="width:14px; height:14px;" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"></circle><line x1="4.93" y1="4.93" x2="19.07" y2="19.07"></line></svg> <span>점검 끄기</span> </button>
                <button id="floatingBtnEnableCheck" class="floating-btn" onclick="openConfirmModal('enable_check')"> <svg class="svg-icon" style="width:14px; height:14px;" viewBox="0 0 24 24"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline></svg> <span>점검 켜기</span> </button>
            </div>
            <div data-monitoring-actions class="floating-action-group" aria-label="장애 및 알림">
                <button class="floating-btn" onclick="openConfirmModal('acknowledge_problem')"> <svg class="svg-icon" style="width:14px; height:14px;" viewBox="0 0 24 24"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline></svg> <span>장애 확인</span> </button>
                <button type="button" id="floatingCustomNotification" class="floating-btn" hidden onclick="openConfirmModal('custom_notification')"><svg aria-hidden="true" class="svg-icon" width="14" height="14" viewBox="0 0 24 24"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9m-8 12a2 2 0 0 0 4 0"/></svg><span>사용자 지정 알림</span></button>
            </div>
        </div>
    </div>
    <button class="floating-btn" id="floatingClearSelection" onclick="clearAllSelections()"> <span aria-hidden="true">×</span><span>선택 해제</span> </button>
</div>

<dialog id="configDeleteDialog" class="config-delete-dialog" aria-labelledby="configDeleteTitle" aria-describedby="configDeleteDescription">
    <form>
        <h3 class="modal-title" id="configDeleteTitle"></h3>
        <p class="modal-desc" id="configDeleteDescription"></p>
        <ul class="modal-targets-list"></ul>
        <p class="config-delete-error" role="alert"></p>
        <div class="config-delete-buttons">
            <button type="button" class="btn btn-secondary" data-cancel-delete onclick="this.closest('dialog').close()" autofocus>취소</button>
            <button type="submit" class="btn btn-danger" data-confirm-delete>삭제</button>
        </div>
    </form>
</dialog>

<!-- Confirmation Modal Dialog -->
<div id="confirmModal" class="modal-overlay">
    <div class="modal-card">
        <h3 class="modal-title" id="confirmModalTitle">작업 확인</h3>
        <p class="modal-desc" id="confirmModalDesc">선택한 대상에 대해 작업을 수행하시겠습니까?</p>

        <label class="modal-form-label">작업 대상 목록:</label>
        <div id="confirmModalTargetsList" class="modal-targets-list"></div>

        <div id="downtimeOptionsGroup" style="display: none;">
            <div id="modalDtDurationGroup" class="modal-form-group">
                <label class="modal-form-label">다운타임 지속 시간</label>
                <!-- Quick Preset Buttons -->
                <div style="display: flex; gap: 6px; margin-bottom: 8px; flex-wrap: wrap;">
                    <button type="button" class="btn btn-secondary btn-sm dt-preset-btn" onclick="selectDtDurationPreset(30, this)">30분</button>
                    <button type="button" class="btn btn-secondary btn-sm dt-preset-btn active" style="background:var(--toss-blue-light,#eff6ff);color:var(--toss-blue,#3182f6);border-color:var(--toss-blue,#3182f6);font-weight:700;" onclick="selectDtDurationPreset(60, this)">1시간</button>
                    <button type="button" class="btn btn-secondary btn-sm dt-preset-btn" onclick="selectDtDurationPreset(120, this)">2시간</button>
                    <button type="button" class="btn btn-secondary btn-sm dt-preset-btn" onclick="selectDtDurationPreset(240, this)">4시간</button>
                    <button type="button" class="btn btn-secondary btn-sm dt-preset-btn" onclick="selectDtDurationPreset('custom', this)">직접 입력</button>
                </div>

                <select id="modalDtDuration" class="modal-input" onchange="onDtDurationSelectChange(this.value)">
                    <option value="30">30분</option>
                    <option value="60" selected>1시간</option>
                    <option value="120">2시간</option>
                    <option value="240">4시간</option>
                    <option value="480">8시간</option>
                    <option value="1440">24시간 (1일)</option>
                    <option value="custom">직접 입력 (사용자 지정)</option>
                </select>

                <!-- Custom input field (hidden by default) -->
                <div id="modalDtCustomDurationWrap" style="display: none; margin-top: 10px; background: var(--toss-card-hover, #f8fafc); border: 1px solid var(--toss-border, #e2e8f0); border-radius: 10px; padding: 12px 14px;">
                    <div style="font-size: 13px; font-weight: 700; color: var(--toss-text-main); margin-bottom: 6px; display: flex; align-items: center; justify-content: space-between;">
                        <span>종료 일시 직접 지정 (yyyy:mm:dd)</span>
                        <span class="text-xs text-sub" style="font-weight: normal;">시작: 현재 시각</span>
                    </div>

                    <div style="display: flex; gap: 8px; align-items: center;">
                        <input type="text" id="modalDtCustomDateTime" class="modal-input font-mono"
                            placeholder="예: 2026:11:20 18:00 (또는 2026:11:20)"
                            oninput="onDtCustomDateTimeInput(this.value)" style="flex: 1;">
                        <input type="datetime-local" id="modalDtPicker" class="modal-input"
                            style="width: 44px; padding: 4px 6px; cursor: pointer;"
                            title="달력 및 시간 선택"
                            onchange="onDtPickerChange(this.value)">
                    </div>

                    <!-- Calculated Duration Notice -->
                    <div id="modalDtCalcNotice" style="margin-top: 8px; font-size: 12px; color: var(--toss-blue, #3182f6); line-height: 1.4; display: none;"></div>

                    <!-- Or minutes alternative -->
                    <div style="display: flex; align-items: center; justify-content: space-between; margin-top: 10px; padding-top: 8px; border-top: 1px dashed var(--toss-border, #e2e8f0);">
                        <span style="font-size: 12px; color: var(--toss-text-sub);">또는 분 단위 직접 입력:</span>
                        <div style="display: flex; align-items: center; gap: 6px; width: 140px;">
                            <input type="number" id="modalDtCustomMinutes" class="modal-input font-mono" min="1" max="525600"
                                placeholder="예: 45" oninput="onDtCustomMinutesInput(this.value)" style="padding: 4px 8px; height: 30px; font-size: 12px;">
                            <span style="font-size: 12px; font-weight: 600;">분</span>
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-form-group">
                <label class="modal-form-label">사유 / 코멘트</label>
                <input type="text" id="modalDtComment" class="modal-input" placeholder="작업 사유 입력" value="정기 작업">
                <small class="text-sub" style="font-size:11.5px;">원격 Nagios에는 등록한 계정 이름이 작성자로 남습니다. 누가 했는지 알 수 있게 사유 앞에 [로그인 계정]을 붙여 보냅니다.</small>
            </div>
            <div id="modalDtIncludeServicesGroup" class="modal-form-group" hidden style="margin-top: 10px;">
                <label style="display: flex; align-items: center; gap: 8px; font-size: 13px; cursor: pointer;">
                    <input type="checkbox" id="modalDtIncludeServices" checked disabled class="custom-checkbox">
                    <span>선택한 호스트의 모든 서비스에도 다운타임 적용</span>
                </label>
            </div>
        </div>

        <div id="customNotificationFields" class="modal-form-group" hidden>
            <label class="modal-form-label" for="customNotificationMessage">알림 메시지</label>
            <input type="text" id="customNotificationMessage" class="modal-input" maxlength="300" placeholder="수신자에게 전달할 내용을 입력하세요">
        </div>

        <div class="modal-actions">
            <button type="button" class="btn btn-secondary" onclick="closeModal()">취소</button>
            <button type="button" id="confirmModalActionBtn" class="btn btn-primary" onclick="runConfirmedJob()">실행</button>
        </div>
    </div>
</div>

<!-- Dedicated Configuration Management Modal -->
<div id="configModal" class="modal-overlay" style="display:none;" onclick="if(event.target===this) closeModal()"></div>

<!-- Slide-in Host Configuration Drawer -->
<div id="hostConfigDrawer" class="drawer-overlay" style="display:none;" onclick="if(event.target===this) closeHostConfigDrawer()"></div>

<!-- Toast Container -->
<div class="toast-container" role="status" aria-live="polite"></div>
