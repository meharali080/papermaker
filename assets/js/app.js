// PaperMaker App Shell:
// - Sidebar stays mounted
// - Main content changes via fetch (no full reload)
// - URL updates via History API

(function () {
  const appEl = document.getElementById('pmAppShell');
  const contentEl = document.getElementById('pmContent');
  const toggleBtn = document.getElementById('pmSidebarToggle');
  const overlayEl = document.getElementById('pmOverlay');

  if (!appEl || !contentEl) return; // Not on app shell

  const PM_BASE = (window.PM_APP && window.PM_APP.base) ? String(window.PM_APP.base) : '/';
  const PM_ROLE = (window.PM_APP && window.PM_APP.role) ? String(window.PM_APP.role) : '';
  function joinBase(path) {
    const b = PM_BASE.endsWith('/') ? PM_BASE : (PM_BASE + '/');
    const p = String(path || '').replace(/^\/+/, '');
    return b + p;
  }

  const LS_KEY = 'pm_sidebar_collapsed';
  const LS_GROUP_PREFIX = 'pm_sidebar_group_';
  const mqMobile = window.matchMedia ? window.matchMedia('(max-width: 991.98px)') : null;

  function setCollapsed(isCollapsed) {
    if (isCollapsed) appEl.classList.add('pm-collapsed');
    else appEl.classList.remove('pm-collapsed');
    try { localStorage.setItem(LS_KEY, isCollapsed ? '1' : '0'); } catch (e) {}
  }

  function setMobileOpen(isOpen) {
    appEl.classList.toggle('pm-mobile-open', !!isOpen);
    if (overlayEl) overlayEl.setAttribute('aria-hidden', isOpen ? 'false' : 'true');
  }

  function isMobile() {
    return mqMobile ? mqMobile.matches : (window.innerWidth < 992);
  }

  // Restore collapsed state
  try {
    setCollapsed(localStorage.getItem(LS_KEY) === '1');
  } catch (e) {}

  if (toggleBtn) {
    toggleBtn.addEventListener('click', function () {
      if (isMobile()) {
        setMobileOpen(!appEl.classList.contains('pm-mobile-open'));
        return;
      }
      setCollapsed(!appEl.classList.contains('pm-collapsed'));
    });
  }

  // Close on overlay click (mobile)
  if (overlayEl) {
    overlayEl.addEventListener('click', function () {
      setMobileOpen(false);
    });
  }

  function setActiveNav(page) {
    document.querySelectorAll('.pm-nav[data-page]').forEach(function (a) {
      const p = a.getAttribute('data-page');
      if (!p) return;
      a.classList.toggle('active', p === page);
    });
    // Open group if its child is active
    document.querySelectorAll('[data-group]').forEach(function (wrap) {
      const group = wrap.getAttribute('data-group');
      if (!group) return;
      const hasActiveChild = wrap.querySelector('.pm-nav.active');
      if (hasActiveChild) {
        wrap.classList.add('open');
        const btn = wrap.querySelector('[data-toggle-group]');
        if (btn) btn.setAttribute('aria-expanded', 'true');
      }
    });
  }

  // Restore group open states
  document.querySelectorAll('[data-group]').forEach(function (wrap) {
    const group = wrap.getAttribute('data-group');
    if (!group) return;
    try {
      const isOpen = localStorage.getItem(LS_GROUP_PREFIX + group) === '1';
      if (isOpen) {
        wrap.classList.add('open');
        const btn = wrap.querySelector('[data-toggle-group]');
        if (btn) btn.setAttribute('aria-expanded', 'true');
      }
    } catch (e) {}
  });

  // Group dropdown toggles
  document.addEventListener('click', function (e) {
    const btn = e.target.closest && e.target.closest('[data-toggle-group]');
    if (!btn) return;
    const group = btn.getAttribute('data-toggle-group');
    if (!group) return;
    const wrap = btn.closest('[data-group]');
    if (!wrap) return;
    const nextOpen = !wrap.classList.contains('open');
    wrap.classList.toggle('open', nextOpen);
    btn.setAttribute('aria-expanded', nextOpen ? 'true' : 'false');
    try { localStorage.setItem(LS_GROUP_PREFIX + group, nextOpen ? '1' : '0'); } catch (e) {}
  });

  function initSchoolRegisterModal() {
    // In SPA mode, the modal markup is rendered inside #pmContent.
    // Bootstrap modals should live under <body> to correctly lock background scrolling.
    const all = document.querySelectorAll('#pmSchoolModal');
    if (!all || all.length === 0) return;

    // Prefer the modal that is inside the freshly rendered content.
    let modalEl = null;
    all.forEach(function (m) {
      if (!modalEl && m.closest('#pmContent')) modalEl = m;
    });
    if (!modalEl) modalEl = all[all.length - 1];

    // Remove duplicates (can happen after SPA refresh)
    all.forEach(function (m) {
      if (m !== modalEl) {
        try { m.remove(); } catch (e) {}
      }
    });

    // Move modal to body (prevents background scrolling on wheel/touch)
    if (modalEl.parentElement !== document.body) {
      document.body.appendChild(modalEl);
    }

    const titleEl = document.getElementById('pmSchoolModalTitle');
    const actionEl = document.getElementById('pmSchoolAction');
    const idEl = document.getElementById('pmSchoolId');

    const setVal = (id, val) => {
      const el = document.getElementById(id);
      if (el) el.value = val == null ? '' : String(val);
    };

    const setPreviewSrc = (imgId, src) => {
      const img = document.getElementById(imgId);
      if (!img) return;
      if (!src) {
        img.src = joinBase('assets/images/logo-placeholder.svg');
        return;
      }
      // absolute URL or root-relative
      if (/^https?:\/\//i.test(src) || src.startsWith('/')) {
        img.src = src;
      } else {
        img.src = joinBase(src);
      }
    };

    const bindFilePreview = (inputId, imgId) => {
      const input = document.getElementById(inputId);
      const img = document.getElementById(imgId);
      if (!input || !img) return;
      if (input.dataset.pmBound) return;
      input.dataset.pmBound = '1';
      input.addEventListener('change', function () {
        const f = input.files && input.files[0] ? input.files[0] : null;
        if (!f) return;
        const url = URL.createObjectURL(f);
        img.src = url;
      });
    };

    const resetToCreate = () => {
      if (titleEl) titleEl.textContent = 'Register New School';
      if (actionEl) actionEl.value = 'create';
      if (idEl) idEl.value = '';
      setVal('pm_school_name', '');
      setVal('pm_description', '');
      setVal('pm_phone', '');
      setVal('pm_city', '');
      setVal('pm_address', '');
      setVal('pm_country', '');
      setVal('pm_principal_name', '');
      setVal('pm_principal_email', '');
      setVal('pm_admin_username', '');
      setVal('pm_admin_password', '');
      setVal('pm_status', 'active');
      setPreviewSrc('pmLogoPreview', '');
      setPreviewSrc('pmSignaturePreview', '');

      // Create mode: require admin creds
      const u = document.getElementById('pm_admin_username');
      const p = document.getElementById('pm_admin_password');
      const changeRow = document.getElementById('pm_change_password_row');
      const pwEdit = document.getElementById('pm_admin_password_edit');
      if (u) { u.disabled = false; u.required = true; }
      if (p) { p.disabled = false; p.required = true; }
      if (pwEdit) { pwEdit.value = ''; }
      if (changeRow) { changeRow.style.display = 'none'; }
    };

    const createBtn = document.getElementById('pmCreateSchoolBtn');
    if (createBtn && !createBtn.dataset.pmBound) {
      createBtn.dataset.pmBound = '1';
      createBtn.addEventListener('click', resetToCreate);
    }

    document.querySelectorAll('.pm-edit-school').forEach(function (btn) {
      if (btn.dataset.pmBound) return;
      btn.dataset.pmBound = '1';
      btn.addEventListener('click', function () {
        let data = {};

        // Prefer explicit data-* attributes for reliability
        if (btn.dataset.schoolId) {
          data = {
            id: btn.dataset.schoolId || '',
            school_name: btn.dataset.schoolName || '',
            description: btn.dataset.schoolDescription || '',
            phone: btn.dataset.schoolPhone || '',
            city: btn.dataset.schoolCity || '',
            address: btn.dataset.schoolAddress || '',
            country: btn.dataset.schoolCountry || '',
            principal_name: btn.dataset.principalName || '',
            principal_email: btn.dataset.principalEmail || '',
            status: btn.dataset.schoolStatus || 'active',
            school_logo: btn.dataset.schoolLogo || '',
            principal_signature_path: btn.dataset.principalSignaturePath || ''
          };
        } else {
          const raw = btn.getAttribute('data-school') || '{}';
          try { data = JSON.parse(raw); } catch (e) { data = {}; }
        }

        if (titleEl) titleEl.textContent = 'Edit School';
        if (actionEl) actionEl.value = 'update';
        if (idEl) idEl.value = data.id || '';
        setVal('pm_school_name', data.school_name || '');
        setVal('pm_description', data.description || '');
        setVal('pm_phone', data.phone || '');
        setVal('pm_city', data.city || '');
        setVal('pm_address', data.address || '');
        setVal('pm_country', data.country || '');
        setVal('pm_principal_name', data.principal_name || '');
        setVal('pm_principal_email', data.principal_email || '');
        setVal('pm_status', data.status || 'active');
        setPreviewSrc('pmLogoPreview', data.school_logo || '');
        setPreviewSrc('pmSignaturePreview', data.principal_signature_path || '');

        // Edit mode: username fixed, password can be changed via separate field
        const u = document.getElementById('pm_admin_username');
        const p = document.getElementById('pm_admin_password');
        const changeRow = document.getElementById('pm_change_password_row');
        const pwEdit = document.getElementById('pm_admin_password_edit');
        if (u) { u.disabled = true; u.required = false; }
        if (p) { p.value = ''; p.disabled = true; p.required = false; }
        if (pwEdit) { pwEdit.value = ''; }
        if (changeRow) { changeRow.style.display = ''; }
      });
    });

    // Ensure file pickers + previews work (desktop + mobile)
    bindFilePreview('pm_school_logo', 'pmLogoPreview');
    bindFilePreview('pm_principal_signature', 'pmSignaturePreview');

    // Always scroll to top when modal opens (fixes "can't reach uploads" on some devices)
    if (!modalEl.dataset.pmShownBound) {
      modalEl.dataset.pmShownBound = '1';
      modalEl.addEventListener('shown.bs.modal', function () {
        const body = modalEl.querySelector('.modal-body');
        if (body) body.scrollTop = 0;
      });
    }

    // Move Assign Subjects modal to body (SPA-safe)
    const assignModal = document.getElementById('pmAssignSubjectsModal');
    if (assignModal) {
      const allAssign = document.querySelectorAll('#pmAssignSubjectsModal');
      let modalToKeep = null;
      allAssign.forEach(function (m) {
        if (!modalToKeep && m.closest('#pmContent')) modalToKeep = m;
      });
      if (!modalToKeep) modalToKeep = allAssign[allAssign.length - 1];
      allAssign.forEach(function (m) {
        if (m !== modalToKeep) {
          try { m.remove(); } catch (e) {}
        }
      });
      if (modalToKeep && modalToKeep.parentElement !== document.body) {
        document.body.appendChild(modalToKeep);
      }
    }

    // NOTE: For Schools Register we now use normal form POSTs.
    // This keeps the URL as /admin/schoolRegister (pretty URL via .htaccess),
    // lets PHP handle redirects/flash messages, and the app shell/sidebar
    // stay visible because /admin/schoolRegister rewrites internally to app.php.

    // Permission select should update inside SPA (no full navigation)
    const permSel = document.getElementById('pmPermSelect');
    if (permSel && !permSel.dataset.pmBound) {
      permSel.dataset.pmBound = '1';
      permSel.addEventListener('change', function () {
        const v = permSel.value ? ('perm_school_id=' + encodeURIComponent(permSel.value)) : '';
        if (window.PM_APP_NAV && typeof window.PM_APP_NAV.loadPage === 'function') {
          window.PM_APP_NAV.loadPage('schools_register', true, v);
        }
      });
    }
  }

  // Paper Generator Wizard Functions
  window.pmSelectPattern = function(patternId) {
    // Store in localStorage
    try {
      if (patternId) {
        localStorage.setItem('pm_paper_pattern_id', patternId);
      } else {
        localStorage.removeItem('pm_paper_pattern_id');
      }
      // Reset subsequent selections when pattern changes
      localStorage.removeItem('pm_paper_class_id');
      localStorage.removeItem('pm_paper_subject_id');
      localStorage.removeItem('pm_paper_chapter_ids');
      localStorage.setItem('pm_paper_step', '1');
    } catch (e) {}

    // Update session on server
    const formData = new FormData();
    formData.set('update_selection', '1');
    formData.set('pattern_id', patternId || '0');
    formData.set('pattern_reset', '1');
    formData.set('step', '1');

    fetch(window.location.href, {
      method: 'POST',
      body: formData,
      headers: { 'X-PM-PARTIAL': '1', 'X-PM-UPDATE-SELECTION': '1' }
    }).then(function () {
      // Reload with clean URL (preserve admin_generate_paper + school_id for super admin)
      if (window.PM_APP_NAV && typeof window.PM_APP_NAV.loadPage === 'function') {
        var navPage = window.PM_PAPER_NAV_PAGE || 'manual_paper';
        var navQuery = window.PM_PAPER_NAV_QUERY || '';
        window.PM_APP_NAV.loadPage(navPage, true, navQuery);
      }
    }).catch(function (err) {
      console.error('Error updating pattern selection:', err);
      if (window.PM_APP_NAV && typeof window.PM_APP_NAV.loadPage === 'function') {
        var navPage = window.PM_PAPER_NAV_PAGE || 'manual_paper';
        var navQuery = window.PM_PAPER_NAV_QUERY || '';
        window.PM_APP_NAV.loadPage(navPage, true, navQuery);
      }
    });
  };

  window.pmSelectClass = function(classId) {
    // Store in localStorage
    try {
      localStorage.setItem('pm_paper_class_id', classId);
      localStorage.removeItem('pm_paper_subject_id'); // Clear subject when class changes
      localStorage.setItem('pm_paper_step', '2');
    } catch (e) {}
    
    // Update session on server
    const formData = new FormData();
    formData.set('update_selection', '1');
    formData.set('class_id', classId);
    formData.set('step', '2');
    
    fetch(window.location.href, {
      method: 'POST',
      body: formData,
      headers: { 'X-PM-PARTIAL': '1', 'X-PM-UPDATE-SELECTION': '1' }
    }).then(function() {
      // Reload with clean URL (preserve admin_generate_paper + school_id for super admin)
      if (window.PM_APP_NAV && typeof window.PM_APP_NAV.loadPage === 'function') {
        var navPage = window.PM_PAPER_NAV_PAGE || 'manual_paper';
        var navQuery = window.PM_PAPER_NAV_QUERY || '';
        window.PM_APP_NAV.loadPage(navPage, true, navQuery);
      }
    }).catch(function(err) {
      console.error('Error updating selection:', err);
      if (window.PM_APP_NAV && typeof window.PM_APP_NAV.loadPage === 'function') {
        var navPage = window.PM_PAPER_NAV_PAGE || 'manual_paper';
        var navQuery = window.PM_PAPER_NAV_QUERY || '';
        window.PM_APP_NAV.loadPage(navPage, true, navQuery);
      }
    });
  };

  window.pmSelectSubject = function(subjectId) {
    const classId = document.getElementById('pmHiddenClassId')?.value || '';
    
    // Store in localStorage
    try {
      if (classId) localStorage.setItem('pm_paper_class_id', classId);
      localStorage.setItem('pm_paper_subject_id', subjectId);
      localStorage.setItem('pm_paper_step', '3');
    } catch (e) {}
    
    // Update session on server
    const formData = new FormData();
    formData.set('update_selection', '1');
    if (classId) formData.set('class_id', classId);
    formData.set('subject_id', subjectId);
    formData.set('step', '3');
    
    fetch(window.location.href, {
      method: 'POST',
      body: formData,
      headers: { 'X-PM-PARTIAL': '1', 'X-PM-UPDATE-SELECTION': '1' }
    }).then(function() {
      if (window.PM_APP_NAV && typeof window.PM_APP_NAV.loadPage === 'function') {
        var navPage = window.PM_PAPER_NAV_PAGE || 'manual_paper';
        var navQuery = window.PM_PAPER_NAV_QUERY || '';
        window.PM_APP_NAV.loadPage(navPage, true, navQuery);
      }
    }).catch(function(err) {
      console.error('Error updating selection:', err);
      if (window.PM_APP_NAV && typeof window.PM_APP_NAV.loadPage === 'function') {
        var navPage = window.PM_PAPER_NAV_PAGE || 'manual_paper';
        var navQuery = window.PM_PAPER_NAV_QUERY || '';
        window.PM_APP_NAV.loadPage(navPage, true, navQuery);
      }
    });
  };

  window.pmToggleChapter = function(chapterId) {
    const card = document.querySelector('[data-chapter-id="' + chapterId + '"]');
    if (!card) return;
    const checkbox = card.querySelector('.pm-chapter-check');
    if (!checkbox) return;
    
    // Toggle checkbox and visual state (NO PAGE RELOAD)
    checkbox.checked = !checkbox.checked;
    card.classList.toggle('selected', checkbox.checked);
    
    // Update localStorage with selected chapters
    try {
      const allChecked = document.querySelectorAll('.pm-chapter-check:checked');
      const chapterIds = Array.from(allChecked).map(cb => cb.value);
      localStorage.setItem('pm_paper_chapter_ids', JSON.stringify(chapterIds));
    } catch (e) {}
    
    // Update session on server in background (non-blocking, no page reload)
    const formData = new FormData();
    formData.set('update_selection', '1');
    
    const classId = document.getElementById('pmHiddenClassId')?.value || '';
    const subjectId = document.getElementById('pmHiddenSubjectId')?.value || '';
    if (classId) formData.set('class_id', classId);
    if (subjectId) formData.set('subject_id', subjectId);
    
    document.querySelectorAll('.pm-chapter-check:checked').forEach(function(chk) {
      formData.append('chapter_ids[]', chk.value);
    });
    
    // Update in background (don't wait for response)
    fetch(window.location.href, {
      method: 'POST',
      body: formData,
      headers: { 'X-PM-PARTIAL': '1', 'X-PM-UPDATE-SELECTION': '1' }
    }).catch(function(err) {
      console.error('Error updating selection:', err);
    });
    
    // NO PAGE RELOAD - selection is now visual only
  };

  window.pmToggleAllChapters = function() {
    const cards = document.querySelectorAll('.pm-chapter-card');
    const allChecked = Array.from(cards).every(card => card.classList.contains('selected'));
    
    cards.forEach(card => {
      const checkbox = card.querySelector('.pm-chapter-check');
      if (checkbox) {
        checkbox.checked = !allChecked;
        card.classList.toggle('selected', !allChecked);
      }
    });
    
    // Update localStorage
    try {
      const allCheckedBoxes = document.querySelectorAll('.pm-chapter-check:checked');
      const chapterIds = Array.from(allCheckedBoxes).map(cb => cb.value);
      localStorage.setItem('pm_paper_chapter_ids', JSON.stringify(chapterIds));
    } catch (e) {}
    
    const toggleText = document.getElementById('pmToggleChaptersText');
    if (toggleText) toggleText.textContent = allChecked ? 'Select All' : 'Deselect All';
    
    // Update session on server in background (non-blocking, no page reload)
    const formData = new FormData();
    formData.set('update_selection', '1');
    
    const classId = document.getElementById('pmHiddenClassId')?.value || '';
    const subjectId = document.getElementById('pmHiddenSubjectId')?.value || '';
    if (classId) formData.set('class_id', classId);
    if (subjectId) formData.set('subject_id', subjectId);
    
    document.querySelectorAll('.pm-chapter-check:checked').forEach(function(chk) {
      formData.append('chapter_ids[]', chk.value);
    });
    
    fetch(window.location.href, {
      method: 'POST',
      body: formData,
      headers: { 'X-PM-PARTIAL': '1', 'X-PM-UPDATE-SELECTION': '1' }
    }).catch(function(err) {
      console.error('Error updating selection:', err);
    });
    
    // NO PAGE RELOAD - just update the visual state
  };

  // Update exam time
  window.pmUpdateExamTime = function() {
    const timeInput = document.getElementById('pmExamTime');
    if (!timeInput) return;
    
    const examTime = parseInt(timeInput.value) || 30;
    
    // Store in localStorage
    try {
      localStorage.setItem('pm_paper_exam_time', String(examTime));
    } catch (e) {}
    
    // Update session on server
    const formData = new FormData();
    formData.set('update_selection', '1');
    formData.set('exam_time', String(examTime));
    
    fetch(window.location.href, {
      method: 'POST',
      body: formData,
      headers: { 'X-PM-PARTIAL': '1', 'X-PM-UPDATE-SELECTION': '1' }
    }).catch(function(err) {
      console.error('Error updating exam time:', err);
    });
  };

  // Update paper layout settings (medium, size, font size, term) + live preview on Step 4
  window.pmUpdatePaperSettings = function() {
    const mediumEl = document.getElementById('pmPaperMedium');
    const sizeEl = document.getElementById('pmPaperSize');
    const fontEl = document.getElementById('pmPaperFontSize');
    const termEl = document.getElementById('pmPaperTerm');
    const timeEl = document.getElementById('pmExamTime');
    const partsEl = document.getElementById('pmPaperParts');
    const fontFamilyEl = document.getElementById('pmPaperFontFamily');

    const medium = mediumEl ? mediumEl.value : '';
    const size = sizeEl ? sizeEl.value : '';
    const fontSize = fontEl ? fontEl.value : '';
    const term = termEl ? termEl.value : '';
    const time = timeEl ? timeEl.value : '';
    const parts = partsEl ? partsEl.value : '';
    const fontFamily = fontFamilyEl ? fontFamilyEl.value : '';

    // Update small inline preview (no network required)
    const preview = document.getElementById('pmPaperSettingsPreview');
    if (preview) {
      const setSpan = function(field, value) {
        const span = preview.querySelector('[data-preview-field="' + field + '"]');
        if (span) span.textContent = value && String(value).trim() !== '' ? String(value) : '—';
      };
      if (medium !== null) setSpan('medium', medium);
      if (size !== null) setSpan('size', size);
      if (fontSize !== null) setSpan('font', fontSize + ' pt');
      if (time !== null) setSpan('time', time + ' min');
      if (term !== null) setSpan('term', term);
    }

    // Persist settings in session via lightweight POST
    const formData = new FormData();
    formData.set('update_selection', '1');
    if (mediumEl) formData.set('paper_medium', medium);
    if (sizeEl) formData.set('paper_size', size);
    if (fontEl) formData.set('paper_font_size', fontSize);
    if (termEl) formData.set('paper_term', term);
    if (timeEl && time) formData.set('exam_time', time);
    if (partsEl && parts) formData.set('paper_parts', parts);
    if (fontFamilyEl && fontFamily) formData.set('paper_font_family', fontFamily);

    fetch(window.location.href, {
      method: 'POST',
      body: formData,
      headers: { 'X-PM-PARTIAL': '1', 'X-PM-UPDATE-SELECTION': '1' }
    }).catch(function(err) {
      console.error('Error updating paper settings:', err);
    });
  };

  // Toggle paper editor
  window.pmToggleEditor = function() {
    const content = document.getElementById('pmPaperContent');
    const toolbar = document.getElementById('pmEditorToolbar');
    const btn = document.getElementById('pmToggleEditorBtn');
    
    if (!content || !toolbar || !btn) return;
    
    const isEditable = content.contentEditable === 'true';
    
    if (isEditable) {
      // Disable editing
      content.contentEditable = 'false';
      toolbar.style.display = 'none';
      btn.innerHTML = '<i class="fa-solid fa-edit me-2"></i>Edit Paper';
      btn.classList.remove('btn-warning');
      btn.classList.add('btn-info');
    } else {
      // Enable editing
      content.contentEditable = 'true';
      toolbar.style.display = 'block';
      btn.innerHTML = '<i class="fa-solid fa-save me-2"></i>Save & Exit Edit';
      btn.classList.remove('btn-info');
      btn.classList.add('btn-warning');
      
      // Set up editor event listeners
      setupPaperEditor();
    }
  };
  
  // Setup paper editor functionality
  function setupPaperEditor() {
    const content = document.getElementById('pmPaperContent');
    if (!content) return;
    
    // Font family change
    const fontSelect = document.getElementById('pmEditorFont');
    if (fontSelect) {
      fontSelect.addEventListener('change', function() {
        document.execCommand('fontName', false, this.value);
        content.focus();
      });
    }
    
    // Font size change
    const fontSizeSelect = document.getElementById('pmEditorFontSize');
    if (fontSizeSelect) {
      fontSizeSelect.addEventListener('change', function() {
        document.execCommand('fontSize', false, this.value);
        content.focus();
      });
    }
    
    // Text color change
    const colorInput = document.getElementById('pmEditorColor');
    if (colorInput) {
      colorInput.addEventListener('change', function() {
        document.execCommand('foreColor', false, this.value);
        content.focus();
      });
    }
    
    // Update button states based on selection
    content.addEventListener('selectionchange', function() {
      updateEditorButtonStates();
    });
    
    content.addEventListener('mouseup', function() {
      setTimeout(updateEditorButtonStates, 10);
    });
    
    content.addEventListener('keyup', function() {
      updateEditorButtonStates();
    });
  }
  
  // Update editor button states
  function updateEditorButtonStates() {
    const buttons = document.querySelectorAll('#pmEditorToolbar button');
    buttons.forEach(function(btn) {
      const cmd = btn.getAttribute('onclick');
      if (cmd && cmd.includes('execCommand')) {
        const match = cmd.match(/execCommand\('([^']+)'/);
        if (match) {
          const command = match[1];
          try {
            const isActive = document.queryCommandState(command);
            if (isActive) {
              btn.classList.add('active');
              btn.classList.add('btn-primary');
              btn.classList.remove('btn-outline-secondary');
            } else {
              btn.classList.remove('active');
              btn.classList.remove('btn-primary');
              btn.classList.add('btn-outline-secondary');
            }
          } catch (e) {
            // Ignore errors for unsupported commands
          }
        }
      }
    });
  }

  // Reset paper generation - clears all localStorage and session data
  window.pmResetPaperGeneration = function() {
    // Clear all localStorage keys related to paper generation
    try {
      localStorage.removeItem('pm_paper_class_id');
      localStorage.removeItem('pm_paper_subject_id');
      localStorage.removeItem('pm_paper_chapter_ids');
      localStorage.removeItem('pm_paper_step');
      localStorage.removeItem('pm_paper_total_marks');
    } catch (e) {
      console.error('Error clearing localStorage:', e);
    }
    
    // Clear session on server via AJAX
    const formData = new FormData();
    formData.set('reset_paper', '1');
    
    fetch(window.location.href, {
      method: 'POST',
      body: formData,
      headers: { 'X-PM-PARTIAL': '1' }
    }).then(function(response) {
      return response.text();
    }).then(function(html) {
      // Update content
      const contentEl = document.getElementById('pmContent');
      if (contentEl) {
        contentEl.innerHTML = html;
        // Trigger content loaded event
        try {
          document.dispatchEvent(new CustomEvent('pm:contentLoaded', { detail: { page: 'manual_paper', query: '' } }));
        } catch (e) {}
      }
      
      // Update URL to clean version (Step 1); preserve admin_generate_paper+school_id for super admin
      if (window.PM_APP_NAV && typeof window.PM_APP_NAV.loadPage === 'function') {
        var navPage = window.PM_PAPER_NAV_PAGE || 'manual_paper';
        var navQuery = window.PM_PAPER_NAV_QUERY || '';
        window.PM_APP_NAV.loadPage(navPage, true, navQuery);
      }
    }).catch(function(err) {
      console.error('Error resetting paper generation:', err);
      // Even if AJAX fails, try to navigate to Step 1
      pmGoToStep(1);
    });
  };

  // Validate step 3: at least one unit selected. Used by form onsubmit and by optional AJAX flow.
  window.pmStep3Validate = function(event) {
    const checked = document.querySelectorAll('.pm-chapter-check:checked');
    const errEl = document.getElementById('pmStep3UnitsError');
    if (checked.length === 0) {
      if (event && event.preventDefault) event.preventDefault();
      if (errEl) errEl.style.display = 'inline';
      return false;
    }
    if (errEl) errEl.style.display = 'none';
    return true;
  };

  window.pmStep3ContinueWithUnits = function() {
    if (!pmStep3Validate()) return;
    const form = document.getElementById('pmStep3Form');
    if (form) {
      form.submit();
    } else {
      pmGoToStep(4);
    }
  };

  window.pmGoToStep = function(step) {
    // Store step in localStorage
    try {
      localStorage.setItem('pm_paper_step', String(step));
    } catch (e) {}
    
    // Update session on server
    const formData = new FormData();
    formData.set('update_selection', '1');
    formData.set('step', String(step));
    
    // Get current class/subject from hidden inputs
    const classId = document.getElementById('pmHiddenClassId')?.value || '';
    const subjectId = document.getElementById('pmHiddenSubjectId')?.value || '';
    if (classId) formData.set('class_id', classId);
    if (subjectId) formData.set('subject_id', subjectId);
    
    // IMPORTANT: If moving from step 3 to step 4, save selected chapters
    if (step === 4) {
      document.querySelectorAll('.pm-chapter-check:checked').forEach(function(chk) {
        formData.append('chapter_ids[]', chk.value);
      });
      
      // Also update localStorage
      try {
        const allChecked = document.querySelectorAll('.pm-chapter-check:checked');
        const chapterIds = Array.from(allChecked).map(cb => cb.value);
        localStorage.setItem('pm_paper_chapter_ids', JSON.stringify(chapterIds));
      } catch (e) {}
    }
    
    fetch(window.location.href, {
      method: 'POST',
      body: formData,
      headers: { 'X-PM-PARTIAL': '1', 'X-PM-UPDATE-SELECTION': '1' }
    }).then(function() {
      if (window.PM_APP_NAV && typeof window.PM_APP_NAV.loadPage === 'function') {
        var navPage = window.PM_PAPER_NAV_PAGE || 'manual_paper';
        var navQuery = window.PM_PAPER_NAV_QUERY || '';
        window.PM_APP_NAV.loadPage(navPage, true, navQuery);
      }
    }).catch(function(err) {
      console.error('Error updating selection:', err);
      if (window.PM_APP_NAV && typeof window.PM_APP_NAV.loadPage === 'function') {
        var navPage = window.PM_PAPER_NAV_PAGE || 'manual_paper';
        var navQuery = window.PM_PAPER_NAV_QUERY || '';
        window.PM_APP_NAV.loadPage(navPage, true, navQuery);
      }
    });
  };

  window.pmGeneratePaper = function() {
    // Get question type configuration from form
    const form = document.getElementById('pmQuestionTypeForm');
    if (!form) {
      alert('Form not found. Please refresh the page.');
      return;
    }
    
    // Check if at least one question type is selected
    const checkedTypes = document.querySelectorAll('.pm-type-check:checked');
    if (checkedTypes.length === 0) {
      alert('Please select at least one question type to continue.');
      return;
    }
    
    // Create FormData from the form
    const formData = new FormData(form);
    formData.set('generate', '1');
    
    // Debug: Log qconfig data being sent
    console.log('Submitting paper generation with qconfig:');
    for (let pair of formData.entries()) {
      if (pair[0].startsWith('qconfig')) {
        console.log('  ', pair[0], '=', pair[1]);
      }
    }
    
    // Get current class/subject from hidden inputs
    const classId = document.getElementById('pmHiddenClassId')?.value || '';
    const subjectId = document.getElementById('pmHiddenSubjectId')?.value || '';
    if (classId) formData.set('class_id', classId);
    if (subjectId) formData.set('subject_id', subjectId);
    
    // Get selected chapters
    const selectedChapters = [];
    document.querySelectorAll('.pm-chapter-check:checked').forEach(function(chk) {
      selectedChapters.push(chk.value);
      formData.append('chapter_ids[]', chk.value);
    });
    
    // Store in localStorage
    try {
      if (classId) localStorage.setItem('pm_paper_class_id', classId);
      if (subjectId) localStorage.setItem('pm_paper_subject_id', subjectId);
      localStorage.setItem('pm_paper_chapter_ids', JSON.stringify(selectedChapters));
      localStorage.setItem('pm_paper_step', '5'); // Move to Step 5 for selection
    } catch (e) {}
    
    // Submit via POST to keep URL clean
    fetch(window.location.href, {
      method: 'POST',
      body: formData,
      headers: { 'X-PM-PARTIAL': '1' }
    }).then(function(response) {
      return response.text();
    }).then(function(html) {
      // Check if there's an error message in the response
      const tempDiv = document.createElement('div');
      tempDiv.innerHTML = html;
      const errorAlert = tempDiv.querySelector('.alert-danger');
      if (errorAlert) {
        alert(errorAlert.textContent.trim());
        return;
      }
      
      // Update content and reload with clean URL
      const contentEl = document.getElementById('pmContent');
      if (contentEl) {
        contentEl.innerHTML = html;
        // Trigger content loaded event
        try {
          document.dispatchEvent(new CustomEvent('pm:contentLoaded', { detail: { page: 'manual_paper', query: '' } }));
        } catch (e) {}
      }
      
      if (window.PM_APP_NAV && typeof window.PM_APP_NAV.loadPage === 'function') {
        var navPage = window.PM_PAPER_NAV_PAGE || 'manual_paper';
        var navQuery = window.PM_PAPER_NAV_QUERY || '';
        window.PM_APP_NAV.loadPage(navPage, true, navQuery);
      }
    }).catch(function(err) {
      console.error('Error generating paper:', err);
      alert('Failed to generate paper. Please try again.');
    });
  };

  // Save finalized paper (Step 6) so it appears in Saved Papers screen
  window.pmSavePaper = function() {
    var contentEl = document.getElementById('pmPaperContent');
    var csrfEl = document.getElementById('pmSavePaperCsrf');
    var btn = document.getElementById('pmSavePaperBtn');
    if (!contentEl || !csrfEl || !btn) {
      alert('Unable to save paper. Please refresh the page.');
      return;
    }
    var html = contentEl.innerHTML;
    if (!html || !html.trim()) {
      alert('Paper content is empty.');
      return;
    }

    btn.disabled = true;
    var original = btn.innerHTML;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>Saving...';

    var formData = new FormData();
    formData.set('save_paper', '1');
    formData.set('csrf_token', csrfEl.value);
    formData.set('paper_html', html);

    fetch(window.location.href, {
      method: 'POST',
      body: formData,
      headers: { 'X-PM-PARTIAL': '1' }
    }).then(function(res) {
      if (!res.ok) {
        throw new Error('Failed to save paper (HTTP ' + res.status + ').');
      }
      // We don't strictly require JSON here; any 200 is treated as success.
      return res.text();
    }).then(function() {
      btn.innerHTML = '<i class="fa-solid fa-check me-2"></i>Saved';
      setTimeout(function() {
        btn.disabled = false;
        btn.innerHTML = original;
      }, 2000);
    }).catch(function(err) {
      console.error('Error saving paper:', err);
      alert(err.message || 'Failed to save paper. Please try again.');
      btn.disabled = false;
      btn.innerHTML = original;
    });
  };
  
  window.pmToggleAllTypes = function(checkbox) {
    const checks = document.querySelectorAll('.pm-type-check');
    const enabled = checkbox.checked;
    checks.forEach(function(chk) {
      chk.checked = enabled;
      const type = chk.getAttribute('data-type');
      document.querySelectorAll('[data-type="' + type + '"]').forEach(function(input) {
        if (input !== chk) {
          input.disabled = !enabled;
        }
      });
    });
    pmUpdateTotalMarks();
  };

  // Calculate and display total marks dynamically
  window.pmUpdateTotalMarks = function() {
    let totalMarks = 0;
    const rows = document.querySelectorAll('.pm-qtype-row');
    
    rows.forEach(function(row) {
      const checkbox = row.querySelector('.pm-type-check');
      if (!checkbox || !checkbox.checked) return;
      
      const marksInput = row.querySelector('.pm-type-marks');
      const totalInput = row.querySelector('.pm-type-total');
      
      if (marksInput && totalInput) {
        const marksPerQ = parseFloat(marksInput.value) || 0;
        let totalQ = parseInt(totalInput.value) || 0;

        // Enforce that TOTAL QUESTIONS cannot exceed AVAILABLE
        const availableAttr = totalInput.getAttribute('data-available');
        const available = availableAttr != null ? parseInt(availableAttr) || 0 : 0;
        if (available > 0 && totalQ > available) {
          totalQ = available;
          totalInput.value = String(available);
          // Also update "must attempt" max/value for this row
          if (typeof window.pmUpdateMustAttemptMax === 'function') {
            window.pmUpdateMustAttemptMax(totalInput);
          }
        }

        totalMarks += marksPerQ * totalQ;
      }
    });
    
    const displayEl = document.getElementById('pmTotalMarksDisplay');
    const btnEl = document.getElementById('pmTotalMarksBtn');
    if (displayEl) {
      displayEl.textContent = Math.round(totalMarks * 10) / 10; // Round to 1 decimal
    }
    if (btnEl) {
      btnEl.disabled = totalMarks === 0;
    }
  };

  // Update "Must Attempt" max value when "Total Questions" changes
  window.pmUpdateMustAttemptMax = function(totalInput) {
    const row = totalInput.closest('.pm-qtype-row');
    if (!row) return;
    
    const mustInput = row.querySelector('.pm-type-must');
    if (mustInput) {
      const newMax = parseInt(totalInput.value) || 0;
      mustInput.setAttribute('max', newMax);
      mustInput.setAttribute('data-max-total', newMax);
      
      // If current value exceeds new max, adjust it
      const currentValue = parseInt(mustInput.value) || 0;
      if (currentValue > newMax) {
        mustInput.value = newMax;
      }
    }
  };

  // Clear all question type selections (None button)
  window.pmClearAllTypes = function() {
    const checks = document.querySelectorAll('.pm-type-check');
    checks.forEach(function(chk) {
      chk.checked = false;
      const type = chk.getAttribute('data-type');
      document.querySelectorAll('[data-type="' + type + '"]').forEach(function(input) {
        if (input !== chk) {
          input.disabled = true;
        }
      });
    });
    
    const selectAllCheckbox = document.getElementById('pmSelectAllTypes');
    if (selectAllCheckbox) {
      selectAllCheckbox.checked = false;
    }
    
    pmUpdateTotalMarks();
  };
  
  // Handle individual type checkbox changes
  document.addEventListener('change', function(e) {
    if (e.target && e.target.classList.contains('pm-type-check')) {
      const type = e.target.getAttribute('data-type');
      const enabled = e.target.checked;
      document.querySelectorAll('[data-type="' + type + '"]').forEach(function(input) {
        if (input !== e.target) {
          input.disabled = !enabled;
        }
      });
    }
    
    // Update "must attempt" max when "total" changes
    if (e.target && e.target.classList.contains('pm-type-total')) {
      const type = e.target.getAttribute('data-type');
      const total = parseInt(e.target.value) || 0;
      const mustInput = document.querySelector('.pm-type-must[data-type="' + type + '"]');
      if (mustInput) {
        mustInput.max = total;
        if (parseInt(mustInput.value) > total) {
          mustInput.value = total;
        }
      }
    }
  });

  function initPaperGeneratorForm() {
    // Initialize chapter toggle text
    const chapterCards = document.querySelectorAll('.pm-chapter-card');
    const toggleBtn = document.getElementById('pmToggleChaptersText');
    if (toggleBtn && chapterCards.length > 0) {
      const allSelected = Array.from(chapterCards).every(card => card.classList.contains('selected'));
      toggleBtn.textContent = allSelected ? 'Deselect All' : 'Select All';
    }
    
    // Calculate total marks when Step 4 (Question Configuration) loads
    if (typeof pmUpdateTotalMarks === 'function') {
      setTimeout(pmUpdateTotalMarks, 100);
    }
    
    // Initialize Step 5 question selection: run count immediately and on delays so badges/count always update
    if (document.getElementById('pmQuestionSelectionForm') && typeof pmUpdateSelectedCount === 'function') {
      pmUpdateSelectedCount();
      setTimeout(pmUpdateSelectedCount, 50);
      setTimeout(pmUpdateSelectedCount, 150);
      setTimeout(pmUpdateSelectedCount, 400);
    }
  }

  // Step 3 "Continue to Options": submit via AJAX and load Step 4 content (same as clicking step 4), so we never get a blank redirect page
  document.addEventListener('submit', function(e) {
    if (!e.target || e.target.id !== 'pmStep3Form') return;
    e.preventDefault();
    if (typeof pmStep3Validate === 'function' && !pmStep3Validate(e)) return;
    var form = e.target;
    var formData = new FormData(form);
    fetch(window.location.href, {
      method: 'POST',
      body: formData,
      headers: { 'X-PM-PARTIAL': '1', 'X-PM-UPDATE-SELECTION': '1' }
    }).then(function() {
      if (window.PM_APP_NAV && typeof window.PM_APP_NAV.loadPage === 'function') {
        var navPage = window.PM_PAPER_NAV_PAGE || 'manual_paper';
        var navQuery = window.PM_PAPER_NAV_QUERY || '';
        window.PM_APP_NAV.loadPage(navPage, true, navQuery);
      }
    }).catch(function(err) {
      console.error('Error updating selection:', err);
      if (window.PM_APP_NAV && typeof window.PM_APP_NAV.loadPage === 'function') {
        var navPage = window.PM_PAPER_NAV_PAGE || 'manual_paper';
        var navQuery = window.PM_PAPER_NAV_QUERY || '';
        window.PM_APP_NAV.loadPage(navPage, true, navQuery);
      }
    });
  });

  // Delegated change: any question checkbox change updates count and enforces max (Step 5)
  document.addEventListener('change', function(e) {
    if (e.target && e.target.classList && e.target.classList.contains('pm-question-check')) {
      if (typeof pmUpdateSelectedCount === 'function') pmUpdateSelectedCount();
    }
  });

  // Step 5: Question Selection Functions (respect max per type)
  window.pmSelectAllQuestions = function() {
    document.querySelectorAll('.pm-type-card').forEach(function(card) {
      const max = parseInt(card.getAttribute('data-max'), 10) || 0;
      const checkboxes = Array.from(card.querySelectorAll('.pm-question-check'));
      checkboxes.forEach(function(chk) { chk.checked = false; });
      for (let i = 0; i < Math.min(max, checkboxes.length); i++) {
        checkboxes[i].checked = true;
      }
    });
    pmUpdateSelectedCount();
  };

  window.pmDeselectAllQuestions = function() {
    document.querySelectorAll('.pm-question-check').forEach(function(chk) {
      chk.checked = false;
    });
    pmUpdateSelectedCount();
  };

  window.pmAutoSelectQuestions = function() {
    document.querySelectorAll('.pm-type-card').forEach(function(card) {
      const max = parseInt(card.getAttribute('data-max'), 10) || 0;
      const cardBody = card.querySelector('[id^="pmTypeQuestions_"]');
      if (!cardBody) return;
      const checkboxes = Array.from(cardBody.querySelectorAll('.pm-question-check'));
      checkboxes.forEach(function(chk) { chk.checked = false; });
      for (let i = checkboxes.length - 1; i > 0; i--) {
        const j = Math.floor(Math.random() * (i + 1));
        [checkboxes[i], checkboxes[j]] = [checkboxes[j], checkboxes[i]];
      }
      for (let i = 0; i < Math.min(max, checkboxes.length); i++) {
        checkboxes[i].checked = true;
      }
    });
    pmUpdateSelectedCount();
  };
  
  window.pmToggleTypeQuestions = function(type) {
    const typeId = 'pmTypeQuestions_' + type.replace(/ /g, '_');
    const cardBody = document.getElementById(typeId);
    if (cardBody) {
      const isVisible = cardBody.style.display !== 'none';
      cardBody.style.display = isVisible ? 'none' : 'block';
      
      // Update icon
      const btn = cardBody.closest('.card').querySelector('.card-header button');
      if (btn) {
        const icon = btn.querySelector('i');
        if (icon) {
          icon.className = isVisible ? 'fa-solid fa-chevron-right' : 'fa-solid fa-chevron-down';
        }
      }
    }
  };
  
  window.pmUpdateSelectedCount = function() {
    let total = 0;
    document.querySelectorAll('.pm-type-card').forEach(function(card) {
      const max = parseInt(card.getAttribute('data-max'), 10) || 0;
      const checkboxes = Array.from(card.querySelectorAll('.pm-question-check'));
      let count = checkboxes.filter(function(chk) { return chk.checked; }).length;
      if (count > max) {
        let unchecked = 0;
        for (let i = checkboxes.length - 1; i >= 0 && unchecked < count - max; i--) {
          if (checkboxes[i].checked) {
            checkboxes[i].checked = false;
            unchecked++;
          }
        }
        count = max;
      }
      total += count;
      // Disable unchecked checkboxes when quota is reached so user cannot select more
      const atQuota = count >= max;
      checkboxes.forEach(function(chk) {
        chk.disabled = atQuota && !chk.checked;
        var row = chk.closest('.form-check');
        if (row) {
          row.classList.toggle('pm-question-over-quota', chk.disabled);
        }
      });
      const badge = card.querySelector('.pm-type-selected-count');
      if (badge) {
        badge.textContent = count + ' / ' + max + ' selected';
      }
      // When quota is fully selected, collapse this type's question list
      if (atQuota) {
        const cardBody = card.querySelector('[id^="pmTypeQuestions_"]');
        if (cardBody) {
          cardBody.style.display = 'none';
          const btn = card.querySelector('.card-header button');
          if (btn) {
            const icon = btn.querySelector('i');
            if (icon) icon.className = 'fa-solid fa-chevron-right';
          }
        }
      }
    });
    const countEl = document.getElementById('pmSelectedCount');
    if (countEl) {
      countEl.textContent = total;
    }
  };

  // Backup: prevent checking when at max (in case disabled state is missed)
  document.addEventListener('mousedown', function(e) {
    var chk = null;
    if (e.target && e.target.classList && e.target.classList.contains('pm-question-check')) {
      chk = e.target;
    } else if (e.target && e.target.htmlFor) {
      var el = document.getElementById(e.target.htmlFor);
      if (el && el.classList && el.classList.contains('pm-question-check')) chk = el;
    } else if (e.target) {
      var label = e.target.closest && e.target.closest('label');
      if (label && label.htmlFor) {
        var el = document.getElementById(label.htmlFor);
        if (el && el.classList && el.classList.contains('pm-question-check')) chk = el;
      }
    }
    if (!chk) return;
    if (chk.checked) return;
    if (chk.disabled) {
      e.preventDefault();
      e.stopPropagation();
      return;
    }
    var card = chk.closest('.pm-type-card');
    if (!card) return;
    var max = parseInt(card.getAttribute('data-max'), 10) || 0;
    var count = card.querySelectorAll('.pm-question-check:checked').length;
    if (count >= max) {
      e.preventDefault();
      e.stopPropagation();
    }
  }, true);

  // Handle Step 5 form submission
  document.addEventListener('submit', function(e) {
    const form = e.target;
    if (form && form.id === 'pmQuestionSelectionForm') {
      e.preventDefault();
      const formData = new FormData(form);
      // POST to app/content so the route runs alone and can return JSON (no HTML already sent)
      var contentEl = document.getElementById('pmContent');
      var currentPage = (contentEl && contentEl.dataset.currentPage) ? contentEl.dataset.currentPage : 'manual_paper';
      var query = window.location.search ? window.location.search.slice(1) : '';
      var base = (window.PM_APP && window.PM_APP.base) ? String(window.PM_APP.base).replace(/\/$/, '') : '';
      var postUrl = base + '/app/content?page=' + encodeURIComponent(currentPage) + (query ? '&' + query : '');
      fetch(postUrl, {
        method: 'POST',
        body: formData,
        headers: { 'X-PM-PARTIAL': '1' }
      }).then(function(response) {
        return response.text();
      }).then(function(text) {
        if (contentEl) {
          contentEl.innerHTML = text;
          try {
            document.dispatchEvent(new CustomEvent('pm:contentLoaded', { detail: { page: currentPage, query: query } }));
          } catch (e) {}
        }
        if (window.PM_APP_NAV && typeof window.PM_APP_NAV.loadPage === 'function') {
          var navPage = window.PM_PAPER_NAV_PAGE || 'manual_paper';
          var navQuery = window.PM_PAPER_NAV_QUERY || '';
          window.PM_APP_NAV.loadPage(navPage, true, navQuery);
        }
      }).catch(function(err) {
        console.error('Error finalizing questions:', err);
        alert('Failed to finalize questions. Please try again.');
      });
    }
  });

  // Page-specific initializers for SPA content
  document.addEventListener('pm:contentLoaded', function (e) {
    const page = e.detail && e.detail.page ? e.detail.page : '';
    if (page === 'schools_register') {
      initSchoolRegisterModal();
    }
    if (page === 'manual_paper' || page === 'admin_generate_paper') {
      initPaperGeneratorForm();
      // Calculate total marks when Step 4 loads
      if (typeof pmUpdateTotalMarks === 'function') {
        setTimeout(pmUpdateTotalMarks, 100);
      }
    }
    if (page === 'classes_subjects_demo') {
      // AJAX-post forms (keep sidebar)
      // Special handling for Add Subject form - preserve publisher/series after submission
      const addSubjectForm = document.getElementById('pmAddSubjectForm');
      if (addSubjectForm && !addSubjectForm.dataset.pmPreserveBound) {
        addSubjectForm.dataset.pmPreserveBound = '1';
        const originalHandler = addSubjectForm.onsubmit;
        addSubjectForm.addEventListener('submit', function(e) {
          // This will be handled by the pm-ajax-post handler below
          // After successful submission, we'll restore publisher/series via pm:contentLoaded event
        });
      }
      
      document.querySelectorAll('form.pm-ajax-post').forEach(function (f) {
        if (f.dataset.pmBound) return;
        f.dataset.pmBound = '1';
        f.addEventListener('submit', async function (ev) {
          ev.preventDefault();
          const fd = new FormData(f);
          const actionUrl = f.getAttribute('action') || window.location.href;
          await fetch(actionUrl, { method: 'POST', body: fd, headers: { 'X-PM-PARTIAL': '1' } });
          const q = (window.location.search || '').replace(/^\?/, '');
          if (window.PM_APP_NAV && typeof window.PM_APP_NAV.loadPage === 'function') {
            window.PM_APP_NAV.loadPage('classes_subjects_demo', false, q);
          } else {
            window.location.reload();
          }
        });
      });

      const schoolSel = document.getElementById('pmTargetSchoolSelect');
      const gclassSel = document.getElementById('pmGlobalClassSelect');
      const mapSel = document.getElementById('pmMapClassSelect'); // legacy (removed UI)
      const pubSel = document.getElementById('pmPublisherSelect'); // legacy (removed UI)
      const serSel = document.getElementById('pmSeriesSelect'); // legacy (removed UI)
      const pubGlobal = document.getElementById('pmPubGlobalSubject');
      const serGlobal = document.getElementById('pmSerGlobalSubject');

      if (schoolSel && !schoolSel.dataset.pmBound) {
        schoolSel.dataset.pmBound = '1';
        schoolSel.addEventListener('change', function () {
          const qs = 'target_school_id=' + encodeURIComponent(schoolSel.value) + (gclassSel ? '&gclass_id=' + encodeURIComponent(gclassSel.value) : '');
          window.PM_APP_NAV.loadPage('classes_subjects_demo', true, qs);
        });
      }
      if (gclassSel && !gclassSel.dataset.pmBound) {
        gclassSel.dataset.pmBound = '1';
        gclassSel.addEventListener('change', function () {
          const qs = (schoolSel ? 'target_school_id=' + encodeURIComponent(schoolSel.value) + '&' : '') + 'gclass_id=' + encodeURIComponent(gclassSel.value);
          window.PM_APP_NAV.loadPage('classes_subjects_demo', true, qs);
        });
      }
      // mapping selector removed from UI (kept here for backward compatibility)

      // Publisher -> Series filtering (no reload) (legacy school form removed)
      function filterSeries() {
        if (!pubSel || !serSel) return;
        const pid = pubSel.value;
        serSel.disabled = !pid;
        Array.from(serSel.options).forEach(function (opt) {
          if (!opt.value) return; // keep placeholder
          const opid = opt.getAttribute('data-publisher');
          const visible = !pid || (opid === pid);
          opt.hidden = !visible;
        });
        // If current selection is hidden, reset
        const cur = serSel.value;
        const curOpt = serSel.querySelector('option[value="' + cur + '"]');
        if (cur && curOpt && curOpt.hidden) {
          serSel.value = '';
        }
      }
      function syncSubjectEnable() {
        const subj = document.getElementById('pmSubjectName');
        if (!subj || !serSel) return;
        subj.disabled = !serSel.value;
      }

      if (pubSel && serSel && !pubSel.dataset.pmBound) {
        pubSel.dataset.pmBound = '1';
        pubSel.addEventListener('change', function () {
          filterSeries();
          syncSubjectEnable();
        });
        serSel.addEventListener('change', syncSubjectEnable);
        filterSeries();
        syncSubjectEnable();
      }

      // Super admin: Global Subject creation must choose Publisher -> Series -> Name
      function filterSeriesGlobal() {
        if (!pubGlobal || !serGlobal) return;
        const pid = pubGlobal.value;
        serGlobal.disabled = !pid;
        Array.from(serGlobal.options).forEach(function (opt) {
          if (!opt.value) return;
          const opid = opt.getAttribute('data-publisher');
          opt.hidden = !pid || (opid !== pid);
        });
        // reset if hidden
        const cur = serGlobal.value;
        const curOpt = serGlobal.querySelector('option[value="' + cur + '"]');
        if (cur && curOpt && curOpt.hidden) serGlobal.value = '';
      }
      function syncGlobalSubjectEnable() {
        const subj = document.getElementById('pmGlobalSubjectName');
        if (!subj || !serGlobal) return;
        subj.disabled = !serGlobal.value;
      }
      
      // Remember last selected publisher/series
      function restoreLastSelection() {
        try {
          const lastPub = localStorage.getItem('pm_last_publisher');
          const lastSer = localStorage.getItem('pm_last_series');
          if (lastPub && pubGlobal && pubGlobal.querySelector('option[value="' + lastPub + '"]')) {
            pubGlobal.value = lastPub;
            filterSeriesGlobal();
            if (lastSer && serGlobal && serGlobal.querySelector('option[value="' + lastSer + '"]:not([hidden])')) {
              setTimeout(function() {
                serGlobal.value = lastSer;
                syncGlobalSubjectEnable();
              }, 50);
            }
          }
        } catch (e) {}
      }
      
      // Save selection when changed
      if (pubGlobal && !pubGlobal.dataset.pmSaveBound) {
        pubGlobal.dataset.pmSaveBound = '1';
        pubGlobal.addEventListener('change', function() {
          try {
            if (this.value) localStorage.setItem('pm_last_publisher', this.value);
          } catch (e) {}
        });
      }
      if (serGlobal && !serGlobal.dataset.pmSaveBound) {
        serGlobal.dataset.pmSaveBound = '1';
        serGlobal.addEventListener('change', function() {
          try {
            if (this.value) localStorage.setItem('pm_last_series', this.value);
          } catch (e) {}
        });
      }
      
      // Restore on page load and after AJAX reload
      restoreLastSelection();
      
      // Also restore after content is reloaded via AJAX
      document.addEventListener('pm:contentLoaded', function() {
        setTimeout(restoreLastSelection, 100);
      });
      if (pubGlobal && serGlobal && !pubGlobal.dataset.pmBound) {
        pubGlobal.dataset.pmBound = '1';
        pubGlobal.addEventListener('change', function () {
          filterSeriesGlobal();
          syncGlobalSubjectEnable();
        });
        serGlobal.addEventListener('change', syncGlobalSubjectEnable);
        filterSeriesGlobal();
        syncGlobalSubjectEnable();
      }
    }
  });

  function isAppLink(a) {
    if (!a) return false;
    if (!a.classList.contains('pm-nav')) return false;
    const page = a.getAttribute('data-page');
    return !!page;
  }

  function pageToPrettyUrl(page) {
    // Keep these in sync with .htaccess
    switch (page) {
      case 'home': return PM_ROLE === 'super_admin' ? joinBase('admin/dashboard') : (PM_ROLE === 'teacher' ? joinBase('teacher') : joinBase('school'));
      case 'schools_register': return joinBase('admin/schoolRegister');
      case 'global_question_bank_demo': return joinBase('admin/global-question-bank');
      case 'news_alerts_demo': return joinBase('admin/news-alerts');
      case 'stats_demo': return joinBase('admin/revenue-stats');
      case 'classes_subjects_demo':
        return PM_ROLE === 'super_admin' ? joinBase('admin/classes-and-subjects') : joinBase('school/classes-and-subjects');
      case 'manual_paper':
        return PM_ROLE === 'teacher' ? joinBase('teacher/manual-paper') : joinBase('school/manual-paper');
      case 'automatic_paper':
        return PM_ROLE === 'teacher' ? joinBase('teacher/automatic-paper') : joinBase('school/automatic-paper');
      case 'paper_history':
        return PM_ROLE === 'teacher' ? joinBase('teacher/papers/history') : joinBase('school/papers/history');
      case 'paper_pattern':
        return PM_ROLE === 'teacher' ? joinBase('teacher/papers/pattern') : joinBase('school/papers/pattern');
      case 'paper_format':
        return PM_ROLE === 'teacher' ? joinBase('teacher/papers/format') : joinBase('school/papers/format');
      case 'admin_manual_paper': return joinBase('admin/papers/manual');
      case 'admin_automatic_paper': return joinBase('admin/papers/automatic');
      case 'admin_generate_paper': return joinBase('admin/papers/generate');
      case 'admin_paper_history': return joinBase('admin/papers/history');
      case 'paper_generator_demo': return joinBase('teacher/paper-generator');
      case 'my_question_bank_demo': return joinBase('teacher/my-question-bank');
      case 'question_bank_demo': return joinBase('school/question-bank');
      case 'manage_units_questions': return joinBase('admin/manage-units-questions');
      default: return joinBase('app/home');
    }
  }

  function pathToPage(pathname) {
    // Normalize: remove trailing slash
    const p = (pathname || '').replace(/\/+$/, '');
    if (p.endsWith('/admin') || p.endsWith('/admin/dashboard')) return 'home';
    if (p.endsWith('/admin/schoolRegister')) return 'schools_register';
    if (p.endsWith('/admin/global-question-bank')) return 'global_question_bank_demo';
    if (p.endsWith('/admin/news-alerts')) return 'news_alerts_demo';
    if (p.endsWith('/admin/revenue-stats')) return 'stats_demo';
    if (p.endsWith('/admin/classes-and-subjects')) return 'classes_subjects_demo';
    if (p.endsWith('/admin/manage-units-questions')) return 'manage_units_questions';
    if (p.endsWith('/school/classes-and-subjects')) return 'classes_subjects_demo';
    if (p.endsWith('/school')) return 'home';
    if (p.endsWith('/school/manual-paper') || p.endsWith('/teacher/manual-paper')) return 'manual_paper';
    if (p.endsWith('/school/automatic-paper') || p.endsWith('/teacher/automatic-paper')) return 'automatic_paper';
    if (p.endsWith('/school/papers/history') || p.endsWith('/teacher/papers/history')) return 'paper_history';
    if (p.endsWith('/school/papers/pattern') || p.endsWith('/teacher/papers/pattern')) return 'paper_pattern';
    if (p.endsWith('/school/papers/format') || p.endsWith('/teacher/papers/format')) return 'paper_format';
    if (p.endsWith('/admin/papers/generate')) return 'admin_generate_paper';
    if (p.endsWith('/admin/papers/manual')) return 'admin_manual_paper';
    if (p.endsWith('/admin/papers/automatic')) return 'admin_automatic_paper';
    if (p.endsWith('/admin/papers/history')) return 'admin_paper_history';
    if (p.endsWith('/teacher/paper-generator')) return 'paper_generator_demo';
    if (p.endsWith('/teacher/my-question-bank')) return 'my_question_bank_demo';
    if (p.endsWith('/teacher')) return 'home';
    if (p.endsWith('/school/question-bank')) return 'question_bank_demo';

    // Fallback if someone lands on app.php?page=...
    try {
      const u = new URL(window.location.href);
      const q = u.searchParams.get('page');
      if (q) return q;
    } catch (e) {}

    return 'home';
  }

  function getCurrentQuery() {
    const s = window.location.search || '';
    return s.startsWith('?') ? s.slice(1) : s;
  }

  async function loadPage(page, pushState, query) {
    const q = (typeof query === 'string' && query.length) ? query : '';
    // Use app/content (pretty URL) which maps to app_content.php via .htaccess
    const url = joinBase('app/content?page=' + encodeURIComponent(page) + (q ? '&' + q : ''));

    contentEl.innerHTML = '<div class="card pm-card"><div class="card-body">Loading...</div></div>';
    try {
      const res = await fetch(url, {
        headers: { 'X-PM-PARTIAL': '1' }
      });
      const html = await res.text();
      contentEl.innerHTML = html;
      
      // Execute any script tags in the loaded HTML
      // Scripts in innerHTML don't execute automatically for security reasons
      const scripts = contentEl.querySelectorAll('script');
      console.log('[app.js loadPage] Found', scripts.length, 'script tags to execute');
      scripts.forEach(function(oldScript, index) {
        console.log('[app.js loadPage] Executing script', index + 1, 'of', scripts.length);
        const newScript = document.createElement('script');
        Array.from(oldScript.attributes).forEach(function(attr) {
          newScript.setAttribute(attr.name, attr.value);
        });
        newScript.textContent = oldScript.textContent;
        // Execute the script by appending it to head (this actually executes it)
        document.head.appendChild(newScript);
        // Remove the old script from content
        oldScript.parentNode.removeChild(oldScript);
        console.log('[app.js loadPage] Script', index + 1, 'executed');
      });
      
      // Verify pmLoadSubjects is still available after script execution
      setTimeout(function() {
        console.log('[app.js loadPage] After script execution, pmLoadSubjects type:', typeof window.pmLoadSubjects);
        if (typeof window.pmLoadSubjects !== 'function') {
          console.error('[app.js loadPage] WARNING: pmLoadSubjects is not available after script execution!');
        }
      }, 100);
      
      contentEl.dataset.currentPage = page;

      const title = res.headers.get('X-PM-Title');
      if (title) document.title = title;

      if (pushState) {
        const newUrl = pageToPrettyUrl(page) + (q ? ('?' + q) : '');
        history.pushState({ page, query: q }, '', newUrl);
      }
      setActiveNav(page);

      // Mobile UX: hide sidebar after navigation
      if (isMobile()) {
        setMobileOpen(false);
      }

      // Let pages initialize behavior after SPA content swap
      try {
        document.dispatchEvent(new CustomEvent('pm:contentLoaded', { detail: { page, query: q } }));
      } catch (e) {}
    } catch (err) {
      contentEl.innerHTML = '<div class="alert alert-danger mb-0">Failed to load page. Please try again.</div>';
    }
  }

  // Expose loadPage to page modules (modal forms)
  try {
    window.PM_APP_NAV = window.PM_APP_NAV || {};
    window.PM_APP_NAV.loadPage = loadPage;
  } catch (e) {}
})();

// Define pmLoadSubjects function globally OUTSIDE the IIFE so it's always available
// This ensures it works even if page scripts don't execute
console.log('[app.js] Defining pmLoadSubjects function...');
window.pmLoadSubjects = function pmLoadSubjects() {
    console.log('[app.js pmLoadSubjects] ========== FUNCTION CALLED ==========');
    const classSelect = document.getElementById('pmSelectClass');
    const loadingEl = document.getElementById('pmSubjectLoading');
    const subjectSelect = document.getElementById('pmSelectSubject');
    
    if (!classSelect) {
      console.error('[app.js pmLoadSubjects] ERROR: classSelect not found!');
      return;
    }
    
    const classId = classSelect.value;
    console.log('[app.js pmLoadSubjects] Class ID from dropdown:', classId);
    
    if (!classId) {
      console.log('[app.js pmLoadSubjects] No classId, clearing subject selection');
      if (loadingEl) loadingEl.style.display = 'none';
      if (subjectSelect) {
        subjectSelect.disabled = true;
        subjectSelect.innerHTML = '<option value="">Select a class first</option>';
      }
      try {
        localStorage.removeItem('pm_units_class_id');
        localStorage.removeItem('pm_units_subject_id');
      } catch (e) {}
      const params = new URLSearchParams();
      if (window.PM_APP_NAV && typeof window.PM_APP_NAV.loadPage === 'function') {
        window.PM_APP_NAV.loadPage('manage_units_questions', true, params.toString());
      }
      return;
    }
    
    // Store class ID in localStorage immediately
    if (classId) {
      try {
        localStorage.setItem('pm_units_class_id', classId);
        console.log('[app.js pmLoadSubjects] Stored classId in localStorage:', classId);
      } catch (e) {
        console.error('[app.js pmLoadSubjects] Error storing in localStorage:', e);
      }
    }
    
    // Show loading state
    console.log('[app.js pmLoadSubjects] Showing loading state');
    if (loadingEl) loadingEl.style.display = 'block';
    if (subjectSelect) {
      subjectSelect.disabled = true;
      subjectSelect.innerHTML = '<option value="">Loading subjects...</option>';
    }
    
    const params = new URLSearchParams();
    params.set('class_id', classId);
    const queryString = params.toString();
    console.log('[app.js pmLoadSubjects] Making AJAX request with params:', queryString);
    
    if (window.PM_APP_NAV && typeof window.PM_APP_NAV.loadPage === 'function') {
      console.log('[app.js pmLoadSubjects] Using PM_APP_NAV.loadPage');
      window.PM_APP_NAV.loadPage('manage_units_questions', true, queryString).then(function() {
        console.log('[app.js pmLoadSubjects] AJAX request completed successfully');
        setTimeout(function() {
          if (loadingEl) {
            loadingEl.style.display = 'none';
            console.log('[app.js pmLoadSubjects] Hiding loading spinner');
          }
          const newSubjectSelect = document.getElementById('pmSelectSubject');
          if (newSubjectSelect) {
            console.log('[app.js pmLoadSubjects] After AJAX, subject dropdown state:', {
              disabled: newSubjectSelect.disabled,
              optionsCount: newSubjectSelect.options.length,
              firstOptionText: newSubjectSelect.options.length > 0 ? newSubjectSelect.options[0].text : 'none',
              firstOptionValue: newSubjectSelect.options.length > 0 ? newSubjectSelect.options[0].value : 'none'
            });
          }
        }, 100);
      }).catch(function(err) {
        console.error('[app.js pmLoadSubjects] ERROR loading subjects:', err);
        if (loadingEl) loadingEl.style.display = 'none';
        if (subjectSelect) {
          subjectSelect.disabled = false;
          subjectSelect.innerHTML = '<option value="">Error loading subjects. Please try again.</option>';
        }
      });
    } else {
      console.log('[app.js pmLoadSubjects] PM_APP_NAV not available, using fallback full page reload');
      const url = new URL(window.location.href);
      url.searchParams.set('class_id', classId);
      url.searchParams.delete('subject_id');
      window.location.href = url.toString();
    }
};

// Verify function is available immediately after definition
console.log('[app.js] pmLoadSubjects function defined and available:', typeof window.pmLoadSubjects);
console.log('[app.js] window.pmLoadSubjects === function:', typeof window.pmLoadSubjects === 'function');
if (typeof window.pmLoadSubjects === 'function') {
  console.log('[app.js] ✅ SUCCESS: pmLoadSubjects is available globally');
  
  // Store a reference to ensure we can restore it if needed
  const originalPmLoadSubjects = window.pmLoadSubjects;
  
  // Monitor and protect the function - re-define if it gets lost
  setInterval(function() {
    if (typeof window.pmLoadSubjects !== 'function') {
      console.warn('[app.js] pmLoadSubjects was lost! Restoring...');
      window.pmLoadSubjects = originalPmLoadSubjects;
    }
  }, 1000);
  
  // Also verify after DOM events that might affect it
  document.addEventListener('pm:contentLoaded', function() {
    setTimeout(function() {
      if (typeof window.pmLoadSubjects !== 'function') {
        console.warn('[app.js] pmLoadSubjects lost after contentLoaded! Restoring...');
        window.pmLoadSubjects = originalPmLoadSubjects;
      } else {
        console.log('[app.js] pmLoadSubjects still available after contentLoaded');
      }
    }, 50);
  });
} else {
  console.error('[app.js] ❌ ERROR: pmLoadSubjects is NOT available!');
}

// Note: The rest of the app code that uses contentEl, loadPage, etc. 
// is in the original IIFE that closed at line 1370
// This function is now globally available


