(function () {
  'use strict';

  var CFG = window.VianzaStudioConfig || {};
  var FA = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];

  function toFa(v) {
    return String(v).replace(/\d/g, function (d) {
      return FA[Number(d)];
    });
  }

  function fmtPrice(n) {
    return toFa(Math.round(Number(n) || 0).toLocaleString('en-US')) + ' تومان';
  }

  function esc(str) {
    return String(str || '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  // Detect ?kiosk=1 cleanly in browser too so page caching cannot override kiosk link
  var urlParams = new URLSearchParams(window.location.search);
  var activeMode = urlParams.get('kiosk') === '1' ? 'kiosk' : (CFG.mode || 'online');

  var THEME_STORAGE_KEY = 'vianza_studio_theme';
  var SUN_SVG = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41"/></svg>';
  var MOON_SVG = '<svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z"/></svg>';

  function resolveAutoTehranTheme() {
    try {
      var parts = new Intl.DateTimeFormat('en-GB', {
        timeZone: 'Asia/Tehran',
        hour: '2-digit',
        minute: '2-digit',
        hour12: false
      }).format(new Date()).split(':');
      var hhmm = Number(parts[0]) * 100 + Number(parts[1]);
      return (hhmm >= 600 && hhmm < 1830) ? 'light' : 'dark';
    } catch (e) {
      var d = new Date();
      var localHHMM = d.getHours() * 100 + d.getMinutes();
      return (localHHMM >= 600 && localHHMM < 1830) ? 'light' : 'dark';
    }
  }

  function resolveInitialTheme() {
    if (CFG.allowThemeToggle) {
      try {
        var saved = localStorage.getItem(THEME_STORAGE_KEY);
        if (saved === 'light' || saved === 'dark') return saved;
      } catch (e) {}
    }
    if (CFG.colorTheme === 'light' || CFG.colorTheme === 'dark') {
      return CFG.colorTheme;
    }
    return resolveAutoTehranTheme();
  }

  function applyColorTheme(theme) {
    var rootEl = document.getElementById('vianza-studio-root');
    if (!rootEl) return;
    rootEl.classList.remove('vs-mode-light', 'vs-mode-dark');
    rootEl.classList.add(theme === 'light' ? 'vs-mode-light' : 'vs-mode-dark');
    var toggleBtn = document.getElementById('vs-theme-toggle');
    if (toggleBtn) {
      toggleBtn.innerHTML = theme === 'light' ? MOON_SVG : SUN_SVG;
      toggleBtn.setAttribute('aria-label', theme === 'light' ? 'تغییر به حالت تاریک' : 'تغییر به حالت روشن');
    }
  }

  var OCCASIONS = {
    normal: {
      badge: 'بوتیک هوشمند ویانزا • موجودی لحظه‌ای',
      title: CFG.occasionTitle || 'راحتی و استایل، دقیقاً سایزِ پای شما',
      speech: CFG.occasionSpeech || 'سلام، خوش اومدید به ویانزا! دسته‌بندی دلخواهتون رو انتخاب کنید تا فقط مدل‌های موجودِ امروز رو براتون بیارم.'
    },
    blackfriday: {
      badge: 'بلک فرایدی ویانزا • تخفیف‌های ویژه',
      title: CFG.occasionTitle || 'چه ساعت طلایی‌ای سر زدید! قیمت‌ها امروز سقوط کردن',
      speech: CFG.occasionSpeech || 'سلام، چه ساعت طلایی‌ای سر زدید! امروز تو ویانزا بلک فرایدی واقعی داریم. دسته‌بندی رو انتخاب کنید تا بهترین تخفیف‌ها رو جدا کنم.'
    },
    celebration: {
      badge: 'جشنواره ویژه • مناسبت شما مبارک',
      title: CFG.occasionTitle || 'مناسبتتون مبارک! یه انتخاب خوش‌حس یا هدیه شیک',
      speech: CFG.occasionSpeech || 'سلام و مناسبتتون مبارک! دسته‌بندی رو بزنید تا مدل‌های موجود رو همراه با بسته‌بندی هدیه رایگان براتون آماده کنم.'
    },
    mourning: {
      badge: 'عرض تسلیت مجموعه ویانزا',
      title: CFG.occasionTitle || 'ضمن عرض تسلیت، خوش آمدید به ویانزا',
      speech: CFG.occasionSpeech || 'سلام، ضمن عرض تسلیت در این ایام، خوش آمدید. می‌توانید دسته‌بندی و سایز مورد نظرتان را از موجودی لحظه‌ای انتخاب کنید.'
    }
  };

  var CHARS = {
    sara: {
      name: 'سارا',
      role: 'مشاور راحتی و سایزبندی',
      poses: { welcome: null, curious: null, excited: null, happy: null },
      posesMobile: { welcome: null, curious: null, excited: null, happy: null }
    },
    niloofar: {
      name: 'نیلوفر',
      role: 'استایلیست و طراح ترند',
      poses: { welcome: null, curious: null, excited: null, happy: null },
      posesMobile: { welcome: null, curious: null, excited: null, happy: null }
    },
    arash: {
      name: 'آرش',
      role: 'کارشناس انبار و تخفیف',
      poses: { welcome: null, curious: null, excited: null, happy: null },
      posesMobile: { welcome: null, curious: null, excited: null, happy: null }
    }
  };

  var state = {
    scene: 1,
    theme: resolveInitialTheme(),
    char: CFG.defaultChar || 'sara',
    mode: activeMode,
    category: 'slippers',
    gender: 'all',
    size: '',
    sizeLabel: '',
    sizeCount: 0,
    bagOccasion: 'all',
    tab: CFG.occasion === 'blackfriday' ? 'deals' : 'bestsellers',
    summary: CFG.summary || { slippers: 0, shoes: 0, bags: 0 },
    filtersData: null,
    loadingFilters: false,
    products: [],
    dealsCount: 0,
    crossSell: null,
    includeCrossSell: false,
    giftWrap: CFG.occasion === 'celebration',
    loadingProducts: false,
    seenByKey: {},
    product: null,
    selectedVarIdx: 0,
    galleryIdx: 0,
    lightboxOpen: false,
    lightboxZoomed: false,
    tryOn: [],
    queue: Math.floor(15 + Math.random() * 75),
    addingToCart: false,
    cartMessage: ''
  };

  var filtersCache = new Map();
  var productsCache = new Map();
  var reqTracker = { filtersId: 0, productsId: 0, filtersCtrl: null, productsCtrl: null };

  function removeBackdrop(ctx, w, h, thr) {
    if (window.VianzaBackdrop && typeof window.VianzaBackdrop.smartRemove === 'function') {
      return window.VianzaBackdrop.smartRemove(ctx, w, h, thr);
    }
    return false;
  }

  function loadSheet(charId, url) {
    if (!url) return;
    var img = new Image();
    img.crossOrigin = 'anonymous';
    img.onload = function () {
      var pw = img.naturalWidth / 4;
      var ph = img.naturalHeight;
      var trim = Number((CFG.slicer && CFG.slicer.trimPct) || 0);
      var tx = pw * (trim / 100);
      var ty = ph * (trim / 100);
      var sw = Math.max(10, pw - tx * 2);
      var sh = Math.max(10, ph - ty * 2);
      var sc = sh > 780 ? 780 / sh : 1;
      var ow = Math.round(sw * sc);
      var oh = Math.round(sh * sc);
      var canvas = document.createElement('canvas');
      canvas.width = ow;
      canvas.height = oh;
      var ctx = canvas.getContext('2d', { willReadFrequently: true });
      var keys = ['welcome', 'curious', 'excited', 'happy'];

      keys.forEach(function (poseKey, idx) {
        var pi = (CFG.slicer && CFG.slicer.reverse) ? (3 - idx) : idx;
        ctx.clearRect(0, 0, ow, oh);
        ctx.drawImage(img, pi * pw + tx, ty, sw, sh, 0, 0, ow, oh);
        if (CFG.slicer && CFG.slicer.removeBg) {
          try {
            removeBackdrop(ctx, ow, oh, Number(CFG.slicer.threshold || 235));
          } catch (err) {}
        }
        try {
          CHARS[charId].poses[poseKey] = canvas.toDataURL('image/png');
        } catch (err) {
          CHARS[charId].poses[poseKey] = url;
        }
      });

      if (state.char === charId) {
        render(false);
      }
    };
    img.src = url;
  }

  function loadSinglePose(charId, poseKey, url, targetField) {
    if (!url) return;
    targetField = targetField || 'poses';
    if (!(CFG.slicer && CFG.slicer.removeBgSeparate)) {
      CHARS[charId][targetField][poseKey] = url;
      if (state.char === charId) updatePresenterInPlace();
      return;
    }
    var img = new Image();
    img.crossOrigin = 'anonymous';
    img.onload = function () {
      var sc = img.naturalHeight > 780 ? 780 / img.naturalHeight : 1;
      var ow = Math.round(img.naturalWidth * sc);
      var oh = Math.round(img.naturalHeight * sc);
      var canvas = document.createElement('canvas');
      canvas.width = ow;
      canvas.height = oh;
      var ctx = canvas.getContext('2d', { willReadFrequently: true });
      ctx.drawImage(img, 0, 0, ow, oh);
      try {
        var modified = removeBackdrop(ctx, ow, oh, Number(CFG.slicer.threshold || 235));
        CHARS[charId][targetField][poseKey] = modified ? canvas.toDataURL('image/png') : url;
      } catch (err) {
        CHARS[charId][targetField][poseKey] = url;
      }
      if (state.char === charId) updatePresenterInPlace();
    };
    img.onerror = function () {
      CHARS[charId][targetField][poseKey] = url;
    };
    img.src = url;
  }

  ['sara', 'niloofar', 'arash'].forEach(function (cid) {
    var mode = (CFG.charModes && CFG.charModes[cid]) || 'sheet';
    var separatePoses = (CFG.poses && CFG.poses[cid]) || {};
    var mobilePoses = (CFG.posesMobile && CFG.posesMobile[cid]) || {};
    var hasSeparate = Object.keys(separatePoses).some(function (k) { return !!separatePoses[k]; });
    var hasMobile = Object.keys(mobilePoses).some(function (k) { return !!mobilePoses[k]; });

    if (mode === 'separate' && (hasSeparate || hasMobile)) {
      ['welcome', 'curious', 'excited', 'happy'].forEach(function (pk) {
        if (separatePoses[pk]) {
          loadSinglePose(cid, pk, separatePoses[pk], 'poses');
        }
        if (mobilePoses[pk]) {
          loadSinglePose(cid, pk, mobilePoses[pk], 'posesMobile');
        }
      });
    } else if (CFG.sheets && CFG.sheets[cid]) {
      loadSheet(cid, CFG.sheets[cid]);
    }
  });

  // Live REST + AJAX fetcher with optional AbortSignal
  function fetchJsonWithFallback(restEndpoint, ajaxAction, params, signal) {
    var qs = new URLSearchParams(params || {});
    qs.set('_t', String(Date.now()));
    var restUrl = (CFG.restUrl || '/wp-json/vianza/v1/') + restEndpoint + '?' + qs.toString();

    return fetch(restUrl, { credentials: 'same-origin', cache: 'no-store', signal: signal })
      .then(function (r) {
        if (!r.ok) throw new Error('REST HTTP ' + r.status);
        return r.json();
      })
      .catch(function (err) {
        if (err && err.name === 'AbortError') throw err;
        var ajaxQs = new URLSearchParams(params || {});
        ajaxQs.set('action', ajaxAction);
        ajaxQs.set('_t', String(Date.now()));
        return fetch((CFG.ajaxUrl || '/wp-admin/admin-ajax.php') + '?' + ajaxQs.toString(), {
          credentials: 'same-origin',
          cache: 'no-store',
          signal: signal
        })
          .then(function (r) { return r.json(); })
          .then(function (res) { return res && res.success ? res.data : {}; });
      });
  }

  // Refresh live category summary on load (defeats full-page cache on Step 1)
  fetchJsonWithFallback('summary', 'vianza_studio_summary', {})
    .then(function (data) {
      if (data && data.categories) {
        state.summary = data.categories;
        if (state.scene === 1) render(false);
      }
    })
    .catch(function () {});

  function applyFiltersResult(data) {
    state.filtersData = data || { sizes: [], genders: {}, bagOccasions: [] };
    var sizes = state.filtersData.sizes || [];
    if (state.category !== 'bags') {
      var found = null;
      for (var i = 0; i < sizes.length; i++) {
        if (sizes[i].slug === state.size) { found = sizes[i]; break; }
      }
      if (!found && sizes.length) found = sizes[0];
      state.size = found ? found.slug : '';
      state.sizeLabel = found ? found.label : '';
      state.sizeCount = found ? found.count : 0;
    }
  }

  function loadStep2Filters() {
    var fKey = state.category + '|' + state.gender;
    if (filtersCache.has(fKey)) {
      state.loadingFilters = false;
      applyFiltersResult(filtersCache.get(fKey));
      render(true);
      if (state.category !== 'bags' && state.size) {
        prefetchProducts(state.category, state.gender, state.size, state.bagOccasion, state.tab);
      }
      return;
    }

    if (reqTracker.filtersCtrl) {
      try { reqTracker.filtersCtrl.abort(); } catch (e) {}
    }
    reqTracker.filtersCtrl = window.AbortController ? new AbortController() : null;
    var reqId = ++reqTracker.filtersId;

    state.loadingFilters = true;
    render(true);
    fetchJsonWithFallback('filters', 'vianza_studio_filters', {
      category: state.category,
      gender: state.gender
    }, reqTracker.filtersCtrl ? reqTracker.filtersCtrl.signal : undefined).then(function (data) {
      if (reqId !== reqTracker.filtersId) return;
      state.loadingFilters = false;
      var cleanData = data || { sizes: [], genders: {}, bagOccasions: [] };
      filtersCache.set(fKey, cleanData);
      applyFiltersResult(cleanData);
      render(false);
      if (state.category !== 'bags' && state.size) {
        prefetchProducts(state.category, state.gender, state.size, state.bagOccasion, state.tab);
      }
    }).catch(function (err) {
      if (err && err.name === 'AbortError') return;
      if (reqId !== reqTracker.filtersId) return;
      state.loadingFilters = false;
      state.filtersData = { sizes: [], genders: {}, bagOccasions: [] };
      render(false);
    });
  }

  function productsCacheKey(cat, gender, size, bagOcc, tab) {
    return [cat, gender, cat === 'bags' ? '' : size, bagOcc, tab].join('|');
  }

  function prefetchProducts(cat, gender, size, bagOcc, tab) {
    var pKey = productsCacheKey(cat, gender, size, bagOcc, tab);
    if (productsCache.has(pKey)) return;
    fetchJsonWithFallback('products', 'vianza_studio_products', {
      category: cat,
      gender: gender,
      size: cat === 'bags' ? '' : size,
      bag_occasion: bagOcc,
      tab: tab,
      limit: 24
    }).then(function (data) {
      if (data && Array.isArray(data.products)) {
        productsCache.set(pKey, data);
      }
    }).catch(function () {});
  }

  function prefetchOtherTabs(cat, gender, size, bagOcc, activeTab) {
    ['deals', 'bestsellers', 'seasonal'].forEach(function (t, idx) {
      if (t === activeTab) return;
      var pKey = productsCacheKey(cat, gender, size, bagOcc, t);
      if (productsCache.has(pKey)) return;
      setTimeout(function () {
        prefetchProducts(cat, gender, size, bagOcc, t);
      }, 120 * (idx + 1));
    });
  }

  function applyProductsResult(data, autoPick) {
    state.products = (data && data.products) ? data.products : [];
    state.dealsCount = (data && typeof data.dealsCount === 'number') ? data.dealsCount : 0;
    state.crossSell = (data && data.crossSell) ? data.crossSell : null;
    if (autoPick) {
      pickNextUnseenProduct();
    }
  }

  function loadStep3Products(autoPick) {
    var pKey = productsCacheKey(state.category, state.gender, state.size, state.bagOccasion, state.tab);
    if (productsCache.has(pKey)) {
      state.loadingProducts = false;
      applyProductsResult(productsCache.get(pKey), autoPick);
      render(true);
      prefetchOtherTabs(state.category, state.gender, state.size, state.bagOccasion, state.tab);
      return;
    }

    if (reqTracker.productsCtrl) {
      try { reqTracker.productsCtrl.abort(); } catch (e) {}
    }
    reqTracker.productsCtrl = window.AbortController ? new AbortController() : null;
    var reqId = ++reqTracker.productsId;

    state.loadingProducts = true;
    state.product = null;
    render(true);

    fetchJsonWithFallback('products', 'vianza_studio_products', {
      category: state.category,
      gender: state.gender,
      size: state.category === 'bags' ? '' : state.size,
      bag_occasion: state.bagOccasion,
      tab: state.tab,
      limit: 24
    }, reqTracker.productsCtrl ? reqTracker.productsCtrl.signal : undefined).then(function (data) {
      if (reqId !== reqTracker.productsId) return;
      state.loadingProducts = false;
      var cleanData = data || { products: [], dealsCount: 0, crossSell: null };
      productsCache.set(pKey, cleanData);
      applyProductsResult(cleanData, autoPick);
      render(false);
      prefetchOtherTabs(state.category, state.gender, state.size, state.bagOccasion, state.tab);
    }).catch(function (err) {
      if (err && err.name === 'AbortError') return;
      if (reqId !== reqTracker.productsId) return;
      state.loadingProducts = false;
      state.products = [];
      render(false);
    });
  }

  // Anti-repeat memory per filter combination
  function pickNextUnseenProduct() {
    if (!state.products.length) {
      state.product = null;
      return;
    }
    var key = [state.category, state.gender, state.size, state.bagOccasion, state.tab].join('|');
    if (!state.seenByKey[key]) state.seenByKey[key] = [];
    var seen = state.seenByKey[key];

    var unseen = state.products.filter(function (p) {
      return seen.indexOf(p.id) === -1;
    });

    if (!unseen.length) {
      state.seenByKey[key] = [];
      unseen = state.products;
    }

    var chosen = unseen[0];
    state.seenByKey[key].push(chosen.id);
    state.product = chosen;
    state.selectedVarIdx = 0;
    state.galleryIdx = 0;
  }

  function currentVariation() {
    if (!state.product || !state.product.variations || !state.product.variations.length) {
      return null;
    }
    return state.product.variations[state.selectedVarIdx] || state.product.variations[0];
  }

  function getActiveGallery() {
    var p = state.product;
    if (!p) return [];
    var v = currentVariation();
    var list = (v && Array.isArray(v.gallery) && v.gallery.length)
      ? v.gallery
      : (Array.isArray(p.gallery) && p.gallery.length ? p.gallery : []);
    if (list.length) return list;
    var fallbackImg = (v && v.image) ? v.image : p.image;
    return fallbackImg ? [{ thumb: fallbackImg, display: fallbackImg, full: fallbackImg, alt: p.name }] : [];
  }

  function currentPoseName() {
    return state.scene === 1 ? 'welcome' : state.scene === 2 ? 'curious' : state.scene === 3 ? 'excited' : 'happy';
  }

  function resolveActorSrc(pose) {
    var ch = CHARS[state.char] || CHARS.sara;
    var isMobile = window.innerWidth <= 1024;
    var mobSrc = isMobile ? ch.posesMobile[pose] : null;
    var rawMob = (CFG.posesMobile && CFG.posesMobile[state.char] && CFG.posesMobile[state.char][pose]) || '';
    var rawDesk = (CFG.poses && CFG.poses[state.char] && CFG.poses[state.char][pose]) || '';
    return {
      src: mobSrc || ch.poses[pose] || ch.poses.welcome || null,
      rawUrl: (isMobile && rawMob) ? rawMob : rawDesk
    };
  }

  function shouldUseLedgePose(pose) {
    if (!CFG.mobileLedgeSync) return false;
    var info = resolveActorSrc(pose);
    if (!info.src) return false;
    if (window.innerWidth <= 1024) return true;
    return /ledge|table/i.test(info.rawUrl || '');
  }

  function actorHTML(pose) {
    var ch = CHARS[state.char] || CHARS.sara;
    var src = resolveActorSrc(pose).src;
    if (src) {
      return '<img src="' + src + '" alt="' + esc(ch.name) + '" class="vs-presenter-cutout" />';
    }
    return (
      '<div class="vs-presenter-fallback">' +
        '<div class="vs-avatar-circle">' + esc(ch.name.charAt(0)) + '</div>' +
        '<div><div class="vs-text-main" style="font-weight:900;font-size:16px;">' + esc(ch.name) + '</div>' +
        '<div class="vs-text-muted" style="font-size:12px;margin-top:2px;">' + esc(ch.role) + '</div></div>' +
      '</div>'
    );
  }

  function updatePresenterInPlace() {
    var pose = currentPoseName();
    var col = document.querySelector('#vianza-studio-root .vs-presenter-col');
    if (col) {
      col.innerHTML = actorHTML(pose);
    }
    var grid = document.querySelector('#vianza-studio-root .vs-grid');
    if (grid) {
      grid.classList.toggle('vs-has-ledge-pose', shouldUseLedgePose(pose));
    }
  }

  // Countdown timer for Black Friday
  var timerInterval = null;
  function getTargetTimestamp() {
    if (CFG.bfEndDatetime) {
      var parsed = new Date(CFG.bfEndDatetime).getTime();
      if (!isNaN(parsed) && parsed > Date.now()) return parsed;
    }
    return Date.now() + 4 * 3600 * 1000;
  }
  var bfTargetMs = getTargetTimestamp();

  function updateCountdownDOM() {
    var el = document.getElementById('vs-bf-timer');
    if (!el) return;
    var diff = Math.max(0, bfTargetMs - Date.now());
    var hrs = Math.floor(diff / 3600000);
    var mins = Math.floor((diff % 3600000) / 60000);
    var secs = Math.floor((diff % 60000) / 1000);
    el.textContent =
      toFa(String(hrs).padStart(2, '0')) + ':' +
      toFa(String(mins).padStart(2, '0')) + ':' +
      toFa(String(secs).padStart(2, '0'));
  }

  function animateStage(flipped) {
    if (!window.gsap) return;
    var presenter = document.querySelector('#vianza-studio-root .vs-presenter-col');
    var screen = document.querySelector('#vianza-studio-root .vs-screen-col');
    if (presenter) {
      window.gsap.fromTo(
        presenter,
        { opacity: 0, x: flipped ? -36 : 36, y: 12 },
        { opacity: 1, x: 0, y: 0, duration: 0.45, ease: 'power3.out' }
      );
    }
    if (screen) {
      window.gsap.fromTo(
        screen,
        { opacity: 0, y: 18, scale: 0.985 },
        { opacity: 1, y: 0, scale: 1, duration: 0.42, ease: 'power2.out' }
      );
    }
  }

  function render(withAnimation) {
    var occ = OCCASIONS[CFG.occasion] || OCCASIONS.normal;
    var ch = CHARS[state.char] || CHARS.sara;

    ['sara', 'niloofar', 'arash'].forEach(function (id) {
      var btn = document.getElementById('vs-char-' + id);
      if (btn) btn.classList.toggle('is-active', state.char === id);
    });

    var mOn = document.getElementById('vs-mode-online');
    var mKi = document.getElementById('vs-mode-kiosk');
    if (mOn && mKi) {
      mOn.classList.toggle('is-active', state.mode === 'online');
      mKi.classList.toggle('is-active', state.mode === 'kiosk');
    }

    var kioskPill = document.getElementById('vs-kiosk-pill');
    if (kioskPill) {
      kioskPill.style.display = state.mode === 'kiosk' ? 'inline-flex' : 'none';
    }

    for (var i = 1; i <= 4; i++) {
      var bar = document.getElementById('vs-bar-' + i);
      if (bar) bar.style.width = i <= state.scene ? '100%' : '0%';
    }

    var pose = state.scene === 1 ? 'welcome' : state.scene === 2 ? 'curious' : state.scene === 3 ? 'excited' : 'happy';
    var flipped = state.scene === 2 || state.scene === 4;
    var subtitle = occ.speech;
    var screenHtml = '';

    if (state.scene === 1) {
      var cats = [
        { id: 'slippers', title: 'دمپایی و صندل', desc: 'طبی، کراکس، روفرشی و روزمره', count: state.summary.slippers || 0 },
        { id: 'shoes', title: 'کفش و کتانی', desc: 'اسپورت، پیاده‌روی، نیم‌بوت و بوت', count: state.summary.shoes || 0 },
        { id: 'bags', title: 'کیف و کوله', desc: 'دوشی، پاسپورتی و مجلسی', count: state.summary.bags || 0 }
      ];

      screenHtml =
        '<div class="vs-badge">' + esc(occ.badge) + '</div>' +
        '<h1 class="vs-hero-title">' + esc(occ.title) + '</h1>' +
        '<p class="vs-hero-sub">مسیر خریدتان را انتخاب کنید تا فقط مدل‌های آماده ارسال و موجودی واقعی انبار نمایش داده شود:</p>' +
        (CFG.occasion === 'blackfriday'
          ? '<div class="vs-countdown"><span>فرصت باقی‌مانده حراج:</span><span id="vs-bf-timer" class="vs-countdown-nums">--:--:--</span></div>'
          : '') +
        '<div class="vs-cat-grid">' +
        cats.map(function (c) {
          return (
            '<button type="button" class="vs-cat-card" data-action="pickCat" data-cat="' + c.id + '">' +
              '<div>' +
                '<div class="vs-cat-title">' + esc(c.title) + '</div>' +
                '<div class="vs-cat-desc">' + esc(c.desc) + '</div>' +
              '</div>' +
              '<span class="vs-cat-count">' + (c.count > 0 ? toFa(c.count) + ' مدل موجود' : 'بررسی موجودی') + '</span>' +
            '</button>'
          );
        }).join('') +
        '</div>';
    } else if (state.scene === 2) {
      subtitle = state.category === 'bags'
        ? 'سبک یا کاربرد کیف مورد نظرتان را انتخاب کنید تا مدل‌های موجود را ببینیم.'
        : 'سایز پایتان را انتخاب کنید تا فقط مدل‌هایی که دقیقاً همین الان در انبار موجودند نمایش داده شوند.';

      var fd = state.filtersData || { sizes: [], genders: {}, bagOccasions: [] };
      var genderMap = [
        ['all', 'همه'],
        ['ladies', 'بانوان'],
        ['men', 'آقایان'],
        ['sport', 'اسپورت'],
        ['kids_teen', 'نوجوان و کودک']
      ];

      var genderRow = '<div class="vs-gender-row">' +
        genderMap.map(function (g) {
          if (!fd.genders || typeof fd.genders[g[0]] !== 'number') return '';
          var cnt = fd.genders[g[0]];
          if (g[0] !== 'all' && cnt === 0) return '';
          return '<button type="button" class="vs-chip ' + (state.gender === g[0] ? 'is-active' : '') + '" data-action="setGender" data-gender="' + g[0] + '">' +
            esc(g[1]) + (cnt ? ' (' + toFa(cnt) + ')' : '') +
          '</button>';
        }).join('') +
      '</div>';

      if (state.loadingFilters) {
        screenHtml = '<div class="vs-screen-head"><h2 class="vs-screen-title">در حال بررسی موجودی لحظه‌ای...</h2></div>' +
          '<div class="vs-empty-box">در حال دریافت سایزها و موجودی واقعی از انبار ووکامرس...</div>';
      } else if (state.category === 'bags') {
        var occs = fd.bagOccasions || [];
        var hasBags = fd.totalModels > 0;
        screenHtml =
          '<div class="vs-screen-head">' +
            '<h2 class="vs-screen-title">انتخاب کاربرد کیف و کوله</h2>' +
            '<button type="button" class="vs-link-btn" data-action="go" data-step="1">تغییر دسته</button>' +
          '</div>' +
          (!hasBags
            ? '<div class="vs-empty-box"><p class="vs-text-main" style="margin:0 0 12px;">در حال حاضر موجودی بخش کیف و کوله در انبار به پایان رسیده است.</p><button type="button" class="vs-cta-primary" style="max-width:260px;" data-action="pickCat" data-cat="slippers">مشاهده دمپایی و صندل‌های موجود</button></div>'
            : '<div class="vs-occasion-grid">' + occs.map(function (o) {
                return '<button type="button" class="vs-occasion-card" ' + (o.count === 0 ? 'disabled' : '') + ' data-action="pickBagOccasion" data-occ="' + esc(o.key) + '">' +
                  '<div class="vs-text-main" style="font-weight:900;font-size:14px;">' + esc(o.label) + '</div>' +
                  '<div class="vs-text-muted" style="font-size:11.5px;margin-top:3px;">' + esc(o.desc) + ' (' + toFa(o.count) + ' مدل)</div>' +
                '</button>';
              }).join('') + '</div>'
          );
      } else {
        var sizes = fd.sizes || [];
        screenHtml =
          '<div class="vs-screen-head">' +
            '<h2 class="vs-screen-title">انتخاب سایز پای شما</h2>' +
            '<button type="button" class="vs-link-btn" data-action="go" data-step="1">تغییر دسته</button>' +
          '</div>' +
          genderRow +
          (!sizes.length
            ? '<div class="vs-empty-box"><p style="margin:0 0 12px;">در این فیلتر محصول موجودی یافت نشد.</p><button type="button" class="vs-cta-secondary" style="max-width:220px;" data-action="setGender" data-gender="all">نمایش همه مدل‌ها</button></div>'
            : '<div class="vs-size-grid">' +
                sizes.map(function (sz) {
                  var active = state.size === sz.slug;
                  return '<button type="button" class="vs-size-btn ' + (active ? 'is-active is-selected' : '') + '" ' + (sz.count <= 0 ? 'disabled' : '') + ' data-action="setSize" data-size="' + esc(sz.slug) + '" data-label="' + esc(sz.label) + '" data-count="' + esc(sz.count) + '">' +
                    '<span class="vs-size-num">' + esc(toFa(sz.label)) + '</span>' +
                    '<span class="vs-size-sub">' + toFa(sz.count) + ' مدل</span>' +
                  '</button>';
                }).join('') +
              '</div>' +
              '<div class="vs-step2-cta-wrap">' +
                '<button type="button" id="vs-step2-cta" class="vs-cta-primary" data-action="openShowcase">' +
                  (state.sizeCount > 0
                    ? 'مشاهده ' + toFa(state.sizeCount) + ' مدل موجود در سایز ' + esc(toFa(state.sizeLabel || state.size))
                    : 'مشاهده مدل‌های موجود سایز ' + esc(toFa(state.sizeLabel || state.size))) +
                '</button>' +
              '</div>'
          );
      }
    } else if (state.scene === 3) {
      var tabsHtml =
        '<div class="vs-tabs-bar">' +
          '<div class="vs-tabs-group">' +
            [['deals', 'شکار تخفیف‌ها'], ['bestsellers', 'پرفروش‌ترین‌ها'], ['seasonal', 'جدیدترین‌های فصل']].map(function (t) {
              return '<button type="button" class="vs-tab-btn ' + (state.tab === t[0] ? 'is-active' : '') + '" data-action="setTab" data-tab="' + t[0] + '">' + t[1] + '</button>';
            }).join('') +
          '</div>' +
          '<button type="button" class="vs-link-btn" data-action="go" data-step="2">تغییر سایز / فیلتر</button>' +
        '</div>';

      if (state.loadingProducts) {
        subtitle = 'در حال بررسی لحظه‌ای قیمت و موجودی انبار ویانزا...';
        screenHtml = tabsHtml + '<div class="vs-empty-box">در حال دریافت مشخصات دقیق و موجودی واقعی محصولات...</div>';
      } else if (!state.product) {
        subtitle = 'مدلی مطابق این فیلتر یافت نشد؛ می‌توانید تب پرفروش‌ترین‌ها را بررسی کنید.';
        screenHtml = tabsHtml +
          '<div class="vs-empty-box">' +
            '<p class="vs-text-main" style="margin:0 0 12px;">' +
              (state.tab === 'deals'
                ? 'در حال حاضر برای این سایز کالای تخفیف‌دار فعالی ثبت نشده است.'
                : 'در حال حاضر موجودی این فیلتر به اتمام رسیده است.') +
            '</p>' +
            '<div style="display:flex;gap:10px;justify-content:center;flex-wrap:wrap;">' +
              (state.tab === 'deals'
                ? '<button type="button" class="vs-cta-primary" style="max-width:240px;" data-action="setTab" data-tab="bestsellers">نمایش پرفروش‌ترین‌های موجود</button>'
                : '') +
              '<button type="button" class="vs-cta-secondary" style="max-width:200px;" data-action="go" data-step="2">انتخاب سایز دیگر</button>' +
            '</div>' +
          '</div>';
      } else {
        var p = state.product;
        var v = currentVariation();
        var gallery = getActiveGallery();
        if (state.galleryIdx >= gallery.length) state.galleryIdx = 0;
        var activeSlide = gallery[state.galleryIdx] || null;
        var activeImg = activeSlide ? activeSlide.display : ((v && v.image) ? v.image : p.image);
        var activeAlt = activeSlide ? activeSlide.alt : p.name;
        var activeSku = (v && v.sku) ? v.sku : p.sku;
        var activePrice = (v && v.price) ? v.price : p.price;
        var activeReg = (v && v.regularPrice) ? v.regularPrice : p.oldPrice;
        var activeStock = (v && typeof v.stockQty === 'number') ? v.stockQty : p.stockLeft;
        var isKiosk = state.mode === 'kiosk';

        subtitle = '«' + p.name + '» — ' + p.fabBenefit;

        var colorPills = (p.variations && p.variations.length > 1)
          ? '<div class="vs-color-row">' + p.variations.map(function (vr, idx) {
              return '<button type="button" class="vs-chip ' + (idx === state.selectedVarIdx ? 'is-active' : '') + '" data-action="selectVar" data-idx="' + idx + '">' +
                esc(vr.colorName) + ' (' + toFa(vr.stockQty) + ')' +
              '</button>';
            }).join('') + '</div>'
          : '';

        var hasMultiGal = gallery.length > 1;
        var galDotsHtml = hasMultiGal
          ? '<div class="vs-gal-dots">' + gallery.map(function (_g, gi) {
              return '<button type="button" class="vs-gal-dot ' + (gi === state.galleryIdx ? 'is-active' : '') + '" data-action="galGo" data-gidx="' + gi + '" aria-label="تصویر ' + toFa(gi + 1) + '"></button>';
            }).join('') + '</div>'
          : '';
        var galThumbsHtml = hasMultiGal
          ? '<div class="vs-gal-thumbs">' + gallery.map(function (g, gi) {
              return '<button type="button" class="vs-gal-thumb ' + (gi === state.galleryIdx ? 'is-active' : '') + '" data-action="galGo" data-gidx="' + gi + '"><img src="' + esc(g.thumb) + '" alt="' + esc(g.alt) + '" /></button>';
            }).join('') + '</div>'
          : '';

        screenHtml = tabsHtml +
          '<div class="vs-prod-layout">' +
            '<div class="vs-prod-media-col">' +
              '<div class="vs-prod-media">' +
                (activeImg
                  ? '<img id="vs-main-prod-img" src="' + esc(activeImg) + '" alt="' + esc(activeAlt) + '" data-action="openLightbox" />'
                  : '<div class="vs-sku">' + esc(activeSku) + '</div>') +
                (p.discountPct > 0 ? '<span class="vs-discount-pill">' + toFa(p.discountPct) + '٪ تخفیف</span>' : '') +
                (hasMultiGal ? '<span id="vs-gal-counter" class="vs-gal-counter">' + toFa(state.galleryIdx + 1) + ' / ' + toFa(gallery.length) + '</span>' : '') +
                (hasMultiGal ? '<button type="button" class="vs-gal-arrow vs-gal-prev" data-action="galStep" data-delta="-1" aria-label="تصویر قبلی">‹</button><button type="button" class="vs-gal-arrow vs-gal-next" data-action="galStep" data-delta="1" aria-label="تصویر بعدی">›</button>' : '') +
                (activeImg ? '<button type="button" class="vs-gal-zoom-btn" data-action="openLightbox" title="بزرگنمایی تصویر" aria-label="بزرگنمایی"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/><path d="M11 8v6M8 11h6"/></svg></button>' : '') +
                '<span class="vs-stock-pill">موجودی انبار: ' + toFa(activeStock) + ' عدد</span>' +
              '</div>' +
              galDotsHtml +
              galThumbsHtml +
            '</div>' +
            '<div class="vs-prod-info">' +
              '<div>' +
                '<div class="vs-sku">SKU: ' + esc(activeSku) + '</div>' +
                '<h2 class="vs-prod-name">' + esc(p.name) + '</h2>' +
                colorPills +
                '<ul class="vs-fab-list">' +
                  (p.fabHighlights || []).map(function (h) { return '<li>✓ ' + esc(h) + '</li>'; }).join('') +
                '</ul>' +
              '</div>' +
              '<div class="vs-price-box">' +
                '<div>' +
                  (activeReg > activePrice ? '<div class="vs-price-old">' + fmtPrice(activeReg) + '</div>' : '') +
                  '<div class="vs-price-now">' + fmtPrice(activePrice) + '</div>' +
                '</div>' +
                '<span class="vs-guarantee-badge">ضمانت تعویض سایز نامحدود</span>' +
              '</div>' +
            '</div>' +
          '</div>' +
          '<div class="vs-actions-row">' +
            (isKiosk
              ? '<button type="button" class="vs-cta-primary" data-action="addTryOn">اضافه به سبد پرو (' + toFa(state.tryOn.length) + '/۳)</button>'
              : '<button type="button" class="vs-cta-primary" data-action="go" data-step="4">همینو می‌خوام! (جمع‌بندی و خرید)</button>') +
            '<button type="button" class="vs-cta-secondary" data-action="nextProd">مدل بعدی رو ببینم (' + toFa(state.products.length) + ')</button>' +
          '</div>' +
          (isKiosk && state.tryOn.length
            ? '<button type="button" class="vs-cta-secondary" style="margin-top:10px;border-color:rgba(16,185,129,0.5);color:#a7f3d0;" data-action="go" data-step="4">مشاهده فیش پرو (' + toFa(state.tryOn.length) + ' مدل) و ارسال به انباردار</button>'
            : '');
      }
    } else {
      var prod = state.product;
      var vr = currentVariation();
      var kiosk = state.mode === 'kiosk';

      if (!prod) {
        subtitle = 'ابتدا از مرحله قبل یک مدل موجود را انتخاب کنید.';
        screenHtml = '<div class="vs-empty-box"><p style="margin:0 0 12px;">هنوز محصولی انتخاب نشده است.</p><button type="button" class="vs-cta-primary" style="max-width:240px;" data-action="go" data-step="1">بازگشت به شروع</button></div>';
      } else if (kiosk) {
        subtitle = 'فیش نوبت پرو آماده است؛ کدهای دقیق انبار برای همکار انباردار ثبت شد.';
        var list = state.tryOn.length ? state.tryOn : [{ product: prod, variation: vr }];
        screenHtml =
          '<div class="vs-screen-head">' +
            '<h2 class="vs-screen-title">فیش نوبت پرو • شماره #' + toFa(state.queue) + '</h2>' +
            '<button type="button" class="vs-link-btn" data-action="go" data-step="3">افزودن مدل دیگر</button>' +
          '</div>' +
          list.map(function (it, idx) {
            var iv = it.variation;
            return '<div class="vs-summary-card">' +
              '<div>' +
                '<div class="vs-text-main" style="font-weight:900;font-size:14px;">' + toFa(idx + 1) + '. ' + esc(it.product.name) + '</div>' +
                '<div class="vs-text-muted" style="font-size:12px;">' +
                  (iv ? ('سایز: ' + esc(toFa(iv.sizeLabel)) + ' • رنگ: ' + esc(iv.colorName)) : '') +
                '</div>' +
              '</div>' +
              '<div class="vs-sku" style="color:var(--vs-accent-text);font-weight:800;">' + esc(iv ? iv.sku : it.product.sku) + '</div>' +
            '</div>';
          }).join('') +
          '<button type="button" class="vs-cta-primary" data-action="resetAll">ثبت فیش پرو و شروع مجدد برای مشتری بعدی</button>';
      } else {
        subtitle = 'انتخاب عالی! با یک کلیک دقیقاً همین سایز و رنگ به سبد خرید ووکامرس شما اضافه می‌شود.';
        var pSku = vr ? vr.sku : prod.sku;
        var pPrice = vr ? vr.price : prod.price;
        var pSize = vr ? vr.sizeLabel : 'استاندارد';
        var pColor = vr ? vr.colorName : 'استاندارد';

        screenHtml =
          '<div class="vs-screen-head">' +
            '<h2 class="vs-screen-title">جمع‌بندی نهایی و انتقال به سبد خرید</h2>' +
            '<button type="button" class="vs-link-btn" data-action="go" data-step="3">بازگشت به مدل</button>' +
          '</div>' +
          '<div class="vs-summary-card">' +
            '<div>' +
              '<div class="vs-text-main" style="font-weight:900;font-size:15px;">' + esc(prod.name) + '</div>' +
              '<div class="vs-text-muted" style="font-size:12px;margin-top:4px;">سایز: ' + esc(toFa(pSize)) + ' • رنگ: ' + esc(pColor) + ' • <span dir="ltr">' + esc(pSku) + '</span></div>' +
            '</div>' +
            '<div class="vs-price-now">' + fmtPrice(pPrice) + '</div>' +
          '</div>' +
          (state.crossSell
            ? '<div class="vs-cross-sell">' +
                '<div>' +
                  '<div style="font-size:11px;color:var(--vs-accent-text);font-weight:800;">پیشنهاد مکمل ویانزا</div>' +
                  '<div class="vs-text-main" style="font-size:13px;font-weight:800;">' + esc(state.crossSell.name) + '</div>' +
                  '<div class="vs-text-muted" style="font-size:12px;">' + fmtPrice(state.crossSell.price) + '</div>' +
                '</div>' +
                '<button type="button" class="vs-chip ' + (state.includeCrossSell ? 'is-active' : '') + '" data-action="toggleCrossSell">' +
                  (state.includeCrossSell ? 'اضافه شد ✓' : '+ افزودن به سفارش') +
                '</button>' +
              '</div>'
            : '') +
          (CFG.occasion === 'celebration'
            ? '<label class="vs-gift-label"><input type="checkbox" id="vs-gift-check" ' + (state.giftWrap ? 'checked' : '') + ' /> افزودن بسته‌بندی هدیه رایگان ویانزا (ویژه جشنواره)</label>'
            : '') +
          (state.cartMessage ? '<div style="color:#fda4af;font-size:12px;margin-bottom:10px;">' + esc(state.cartMessage) + '</div>' : '') +
          '<div class="vs-actions-row">' +
            '<button type="button" class="vs-cta-primary" ' + (state.addingToCart ? 'disabled' : '') + ' data-action="addToCart">' +
              (state.addingToCart ? 'در حال افزودن به سبد خرید...' : 'افزودن به سبد خرید و پرداخت') +
            '</button>' +
            '<a href="' + esc(prod.permalink) + '" class="vs-cta-secondary">مشاهده صفحه محصول</a>' +
          '</div>';
      }
    }

    var stageEl = document.getElementById('vs-stage');
    var ledgeClass = shouldUseLedgePose(pose) ? ' vs-has-ledge-pose' : '';
    stageEl.innerHTML =
      '<div class="vs-grid ' + (flipped ? 'is-flipped' : '') + ledgeClass + '">' +
        '<div class="vs-presenter-col">' + actorHTML(pose) + '</div>' +
        '<div class="vs-screen-col"><div class="vs-screen">' + screenHtml + '</div></div>' +
      '</div>';

    document.getElementById('vs-speaker').textContent = ch.name + ' • ' + ch.role;
    document.getElementById('vs-subtitle').textContent = subtitle;

    if (CFG.occasion === 'blackfriday' && state.scene === 1) {
      updateCountdownDOM();
      if (!timerInterval) timerInterval = setInterval(updateCountdownDOM, 1000);
    }

    var giftCheck = document.getElementById('vs-gift-check');
    if (giftCheck) {
      giftCheck.addEventListener('change', function () {
        state.giftWrap = giftCheck.checked;
      });
    }

    if (withAnimation) {
      animateStage(flipped);
    }
  }

  function addToWooCommerceCart() {
    if (!state.product || state.addingToCart) return;
    var vr = currentVariation();
    state.addingToCart = true;
    state.cartMessage = '';
    render(false);

    var fd = new FormData();
    fd.append('action', 'vianza_add_to_cart');
    fd.append('product_id', String(state.product.id));
    fd.append('variation_id', String(vr ? vr.variationId : 0));
    if (state.includeCrossSell && state.crossSell) {
      fd.append('cross_sell_id', String(state.crossSell.id));
      fd.append('cross_sell_var_id', String(state.crossSell.variationId || 0));
    }
    if (state.giftWrap && CFG.occasion === 'celebration') {
      fd.append('gift_wrap', '1');
    }

    fetch(CFG.ajaxUrl || '/wp-admin/admin-ajax.php', {
      method: 'POST',
      credentials: 'same-origin',
      body: fd
    })
      .then(function (r) { return r.json(); })
      .then(function (res) {
        state.addingToCart = false;
        if (res && res.success) {
          window.location.href = (res.data && res.data.cartUrl) ? res.data.cartUrl : (CFG.cartUrl || '/cart/');
        } else {
          state.cartMessage = (res && res.data && res.data.message) ? res.data.message : 'خطا در افزودن به سبد خرید.';
          render(false);
        }
      })
      .catch(function () {
        state.addingToCart = false;
        var fallbackUrl = (CFG.homeUrl || '/') + '?add-to-cart=' + state.product.id + (vr && vr.variationId ? '&variation_id=' + vr.variationId : '');
        window.location.href = fallbackUrl;
      });
  }

  function updateSizeSelectionInPlace(btn) {
    state.size = btn.dataset.size || '';
    state.sizeLabel = btn.dataset.label || state.size;
    state.sizeCount = Number(btn.dataset.count) || 0;

    var grid = btn.closest('.vs-size-grid');
    if (grid) {
      var prev = grid.querySelector('.vs-size-btn.is-active, .vs-size-btn.is-selected');
      if (prev) prev.classList.remove('is-active', 'is-selected');
      btn.classList.add('is-active', 'is-selected');
    }

    var ctaBtn = document.getElementById('vs-step2-cta');
    if (ctaBtn) {
      ctaBtn.textContent = state.sizeCount > 0
        ? ('مشاهده ' + toFa(state.sizeCount) + ' مدل موجود در سایز ' + toFa(state.sizeLabel))
        : ('مشاهده مدل‌های موجود سایز ' + toFa(state.sizeLabel));
    }

    var subEl = document.getElementById('vs-subtitle');
    if (subEl) {
      subEl.textContent = 'سایز ' + toFa(state.sizeLabel) + ' انتخاب شد (' + toFa(state.sizeCount) + ' مدل موجود). دکمه زیر را لمس کنید.';
    }

    if (state.size) {
      prefetchProducts(state.category, state.gender, state.size, state.bagOccasion, state.tab);
    }
  }

  function setGallerySlideInPlace(idx) {
    var gallery = getActiveGallery();
    if (!gallery.length) return;
    state.galleryIdx = ((idx % gallery.length) + gallery.length) % gallery.length;
    var slide = gallery[state.galleryIdx];

    var mainImg = document.getElementById('vs-main-prod-img');
    if (mainImg && slide) {
      mainImg.src = slide.display;
      mainImg.alt = slide.alt || '';
    }
    var counter = document.getElementById('vs-gal-counter');
    if (counter) {
      counter.textContent = toFa(state.galleryIdx + 1) + ' / ' + toFa(gallery.length);
    }
    document.querySelectorAll('#vianza-studio-root .vs-gal-dot').forEach(function (d, di) {
      d.classList.toggle('is-active', di === state.galleryIdx);
    });
    document.querySelectorAll('#vianza-studio-root .vs-gal-thumb').forEach(function (t, ti) {
      t.classList.toggle('is-active', ti === state.galleryIdx);
    });

    if (state.lightboxOpen) {
      renderLightbox();
    }
  }

  function renderLightbox() {
    var rootEl = document.getElementById('vianza-studio-root');
    if (!rootEl) return;
    var existing = document.getElementById('vs-lightbox-modal');
    if (!state.lightboxOpen) {
      if (existing) existing.remove();
      return;
    }
    var gallery = getActiveGallery();
    if (!gallery.length) return;
    if (state.galleryIdx >= gallery.length) state.galleryIdx = 0;
    var slide = gallery[state.galleryIdx];
    var multi = gallery.length > 1;

    if (!existing) {
      existing = document.createElement('div');
      existing.id = 'vs-lightbox-modal';
      existing.className = 'vs-lightbox';
      rootEl.appendChild(existing);
    }

    existing.innerHTML =
      '<div class="vs-lb-toolbar">' +
        '<div style="display:flex;gap:8px;align-items:center;">' +
          '<button type="button" class="vs-lb-btn" data-action="closeLightbox">✕ بستن</button>' +
          '<button type="button" class="vs-lb-btn" data-action="toggleLbZoom">' + (state.lightboxZoomed ? 'بازگردانی زوم' : 'بزرگنمایی ۲x') + '</button>' +
        '</div>' +
        '<div style="font-size:13px;font-weight:800;">' + (multi ? toFa(state.galleryIdx + 1) + ' / ' + toFa(gallery.length) : '') + '</div>' +
      '</div>' +
      (multi ? '<button type="button" class="vs-lb-nav vs-lb-prev" data-action="galStep" data-delta="-1" aria-label="قبلی">‹</button><button type="button" class="vs-lb-nav vs-lb-next" data-action="galStep" data-delta="1" aria-label="بعدی">›</button>' : '') +
      '<div class="vs-lb-stage">' +
        '<img src="' + esc(slide.full) + '" alt="' + esc(slide.alt) + '" class="vs-lb-img ' + (state.lightboxZoomed ? 'is-zoomed' : '') + '" data-action="toggleLbZoom" />' +
      '</div>';
  }

  function goToScene(step) {
    step = Math.max(1, Math.min(4, Number(step) || 1));
    if (step === state.scene) return;
    if (step === 2 && !state.filtersData) {
      state.scene = 2;
      loadStep2Filters();
      return;
    }
    if (step === 3 && !state.products.length) {
      state.scene = 3;
      loadStep3Products(true);
      return;
    }
    if (step === 4 && !state.product) {
      return;
    }
    state.scene = step;
    render(true);
  }

  // Delegated click listener inside #vianza-studio-root
  var root = document.getElementById('vianza-studio-root');
  if (root) {
    applyColorTheme(state.theme);

    root.addEventListener('click', function (e) {
      var lbModal = document.getElementById('vs-lightbox-modal');
      if (lbModal && e.target === lbModal) {
        state.lightboxOpen = false;
        state.lightboxZoomed = false;
        renderLightbox();
        return;
      }

      var themeBtn = e.target.closest('#vs-theme-toggle');
      if (themeBtn) {
        state.theme = state.theme === 'light' ? 'dark' : 'light';
        applyColorTheme(state.theme);
        try { localStorage.setItem(THEME_STORAGE_KEY, state.theme); } catch (err) {}
        return;
      }

      var btn = e.target.closest('[data-action], [data-char], [data-mode], [data-step]');
      if (!btn) return;

      if (btn.dataset.char) {
        state.char = btn.dataset.char;
        render(true);
        return;
      }
      if (btn.dataset.mode) {
        state.mode = btn.dataset.mode;
        render(false);
        return;
      }
      if (btn.dataset.step && !btn.dataset.action) {
        goToScene(btn.dataset.step);
        return;
      }

      var act = btn.dataset.action;
      if (act === 'go') {
        goToScene(btn.dataset.step);
      } else if (act === 'pickCat') {
        state.category = btn.dataset.cat;
        state.gender = 'all';
        state.size = '';
        state.sizeLabel = '';
        state.sizeCount = 0;
        state.bagOccasion = 'all';
        state.scene = 2;
        loadStep2Filters();
      } else if (act === 'setGender') {
        state.gender = btn.dataset.gender;
        loadStep2Filters();
      } else if (act === 'setSize') {
        updateSizeSelectionInPlace(btn);
      } else if (act === 'pickBagOccasion') {
        state.bagOccasion = btn.dataset.occ;
        state.scene = 3;
        loadStep3Products(true);
      } else if (act === 'openShowcase') {
        state.scene = 3;
        loadStep3Products(true);
      } else if (act === 'setTab') {
        state.tab = btn.dataset.tab;
        loadStep3Products(true);
      } else if (act === 'selectVar') {
        state.selectedVarIdx = Number(btn.dataset.idx) || 0;
        state.galleryIdx = 0;
        render(false);
      } else if (act === 'galGo') {
        setGallerySlideInPlace(Number(btn.dataset.gidx) || 0);
      } else if (act === 'galStep') {
        setGallerySlideInPlace(state.galleryIdx + (Number(btn.dataset.delta) || 1));
      } else if (act === 'openLightbox') {
        state.lightboxOpen = true;
        state.lightboxZoomed = false;
        renderLightbox();
      } else if (act === 'closeLightbox') {
        state.lightboxOpen = false;
        state.lightboxZoomed = false;
        renderLightbox();
      } else if (act === 'toggleLbZoom') {
        state.lightboxZoomed = !state.lightboxZoomed;
        renderLightbox();
      } else if (act === 'nextProd') {
        pickNextUnseenProduct();
        render(true);
      } else if (act === 'addTryOn') {
        if (state.tryOn.length >= 3 || !state.product) return;
        state.tryOn.push({ product: state.product, variation: currentVariation() });
        render(false);
      } else if (act === 'toggleCrossSell') {
        state.includeCrossSell = !state.includeCrossSell;
        render(false);
      } else if (act === 'addToCart') {
        addToWooCommerceCart();
      } else if (act === 'resetAll') {
        state.tryOn = [];
        state.queue += 1;
        state.product = null;
        state.products = [];
        state.scene = 1;
        render(true);
      }
    });

    // Horizontal swipe ONLY inside product media or lightbox (never interferes with vertical page scroll)
    var galTouch = { x: 0, y: 0, active: false };
    root.addEventListener('touchstart', function (e) {
      if (!e.touches || !e.touches[0]) return;
      if (e.target.closest('.vs-prod-media, .vs-lb-stage')) {
        galTouch.x = e.touches[0].clientX;
        galTouch.y = e.touches[0].clientY;
        galTouch.active = true;
      } else {
        galTouch.active = false;
      }
    }, { passive: true });

    root.addEventListener('touchend', function (e) {
      if (!galTouch.active || !e.changedTouches || !e.changedTouches[0]) return;
      galTouch.active = false;
      var dx = e.changedTouches[0].clientX - galTouch.x;
      var dy = e.changedTouches[0].clientY - galTouch.y;
      if (Math.abs(dx) > Math.abs(dy) && Math.abs(dx) > 35) {
        setGallerySlideInPlace(state.galleryIdx + (dx < 0 ? 1 : -1));
      }
    }, { passive: true });

    // Lightbox keyboard navigation (Esc / Left / Right)
    document.addEventListener('keydown', function (e) {
      if (!state.lightboxOpen) return;
      if (e.key === 'Escape') {
        state.lightboxOpen = false;
        state.lightboxZoomed = false;
        renderLightbox();
      } else if (e.key === 'ArrowRight') {
        setGallerySlideInPlace(state.galleryIdx - 1);
      } else if (e.key === 'ArrowLeft') {
        setGallerySlideInPlace(state.galleryIdx + 1);
      }
    });

    // Responsive presenter image swap across 1024px breakpoint
    var wasMobileBp = window.innerWidth <= 1024;
    var resizeTimer = null;
    window.addEventListener('resize', function () {
      clearTimeout(resizeTimer);
      resizeTimer = setTimeout(function () {
        var nowMobileBp = window.innerWidth <= 1024;
        if (nowMobileBp !== wasMobileBp) {
          wasMobileBp = nowMobileBp;
          updatePresenterInPlace();
        }
      }, 150);
    });

    // Smart desktop-only wheel navigation (100% disabled on mobile/tablet/touch devices)
    var lastNav = 0;
    function hasScrollableAncestorNotAtEdge(el, deltaY) {
      var cur = el;
      while (cur && cur !== root) {
        var style = window.getComputedStyle(cur);
        var oy = style.overflowY;
        if ((oy === 'auto' || oy === 'scroll') && cur.scrollHeight > cur.clientHeight + 2) {
          if (deltaY > 0 && cur.scrollTop + cur.clientHeight < cur.scrollHeight - 2) return true;
          if (deltaY < 0 && cur.scrollTop > 2) return true;
        }
        cur = cur.parentElement;
      }
      return false;
    }

    root.addEventListener('wheel', function (e) {
      if (window.innerWidth <= 1024) return;
      if (window.matchMedia && window.matchMedia('(pointer: coarse)').matches) return;
      if (e.target.closest('.vs-size-grid, .vs-bottom-hud')) return;
      if (hasScrollableAncestorNotAtEdge(e.target, e.deltaY)) return;
      if (Math.abs(e.deltaY) < 35) return;

      var atDocBottom = (window.innerHeight + window.scrollY) >= (document.documentElement.scrollHeight - 4);
      var atDocTop = window.scrollY <= 4;

      var now = Date.now();
      if (now - lastNav < 750) return;

      if (e.deltaY > 0 && state.scene === 1 && atDocBottom) {
        lastNav = now;
        goToScene(2);
      } else if (e.deltaY < 0 && state.scene > 1 && atDocTop) {
        lastNav = now;
        goToScene(state.scene - 1);
      }
    }, { passive: true });
  }

  render(true);
})();
