/*
 * api-client.js — pembungkus fetch/XHR untuk API yp_convert.
 * - Menyertakan header CSRF (dari <meta>) pada setiap POST/DELETE.
 * - Memperbarui token bila server mengirim header token baru.
 * - 403 csrf_failed: muat ulang token sekali (GET /api/status) lalu ulangi request.
 * - Galat dinormalisasi menjadi ApiError {status, code, message, retryAfter}.
 * Diekspos sebagai window.YPApi.
 */
(function (global) {
  'use strict';

  var MUTATING = { POST: 1, PUT: 1, PATCH: 1, DELETE: 1 };

  function meta(name) {
    return document.querySelector('meta[name="' + name + '"]');
  }

  function csrfHeaderName() {
    var m = meta('csrf-header');
    return (m && m.content) || 'X-CSRF-TOKEN';
  }

  function csrfToken() {
    var m = meta('csrf-token');
    return (m && m.content) || '';
  }

  function setCsrfToken(value) {
    var m = meta('csrf-token');
    if (m && value) { m.setAttribute('content', value); }
  }

  /* Basis URL API diturunkan dari lokasi halaman agar tetap benar di subfolder / index.php. */
  function apiBase() {
    var path = global.location.pathname || '/';
    var idx = path.indexOf('/index.php');
    if (idx !== -1) { return path.slice(0, idx) + '/index.php/api/'; }
    if (path.charAt(path.length - 1) !== '/') { path += '/'; }
    return path + 'api/';
  }

  function url(path) {
    return apiBase() + String(path).replace(/^\/+/, '');
  }

  function ApiError(status, code, message, retryAfter) {
    var e = new Error(message);
    e.name = 'ApiError';
    e.status = status;
    e.code = code;
    e.retryAfter = retryAfter || null;
    return e;
  }

  function parseRetryAfter(value) {
    if (!value) { return null; }
    var n = Number(value);
    if (isFinite(n) && n >= 0) { return Math.ceil(n); }
    var d = Date.parse(value);
    if (!isNaN(d)) { return Math.max(0, Math.ceil((d - Date.now()) / 1000)); }
    return null;
  }

  function parseBody(text) {
    if (!text) { return null; }
    try { return JSON.parse(text); } catch (e) { return null; }
  }

  function genericMessage(status) {
    if (status === 404) { return 'Data tidak ditemukan.'; }
    if (status === 413) { return 'Ukuran file melebihi batas yang diizinkan.'; }
    if (status === 429) { return 'Terlalu banyak permintaan. Coba lagi sebentar lagi.'; }
    if (status >= 500) { return 'Terjadi gangguan pada server. Coba lagi nanti.'; }
    return 'Permintaan gagal (kode ' + status + ').';
  }

  function networkError() {
    return ApiError(0, 'network', 'Koneksi ke server terputus. Periksa jaringan Anda.');
  }

  /* Transport berbasis fetch (non-upload). */
  function viaFetch(method, fullUrl, opts) {
    var headers = { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
    var init = { method: method, headers: headers, credentials: 'same-origin', cache: 'no-store' };
    if (MUTATING[method]) { headers[csrfHeaderName()] = csrfToken(); }
    if (opts.json !== undefined) {
      headers['Content-Type'] = 'application/json';
      init.body = JSON.stringify(opts.json);
    }
    return fetch(fullUrl, init).then(function (r) {
      return r.text().then(function (text) {
        return { status: r.status, ok: r.ok, data: parseBody(text), header: function (n) { return r.headers.get(n); } };
      });
    }, function () { throw networkError(); });
  }

  /* Transport berbasis XHR (upload dengan progres). */
  function viaXhr(method, fullUrl, opts, handle) {
    return new Promise(function (resolve, reject) {
      var xhr = new XMLHttpRequest();
      handle.xhr = xhr;
      xhr.open(method, fullUrl, true);
      xhr.setRequestHeader('Accept', 'application/json');
      xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
      if (MUTATING[method]) { xhr.setRequestHeader(csrfHeaderName(), csrfToken()); }
      if (opts.onProgress && xhr.upload) {
        xhr.upload.onprogress = function (ev) {
          if (ev.lengthComputable) { opts.onProgress(ev.loaded, ev.total); }
        };
      }
      xhr.onload = function () {
        resolve({
          status: xhr.status,
          ok: xhr.status >= 200 && xhr.status < 300,
          data: parseBody(xhr.responseText),
          header: function (n) { return xhr.getResponseHeader(n); }
        });
      };
      xhr.onerror = function () { reject(networkError()); };
      xhr.ontimeout = function () { reject(networkError()); };
      xhr.onabort = function () { reject(ApiError(0, 'aborted', 'Dibatalkan.')); };
      xhr.send(opts.formData);
    });
  }

  function syncToken(res) {
    var t = res.header(csrfHeaderName()) || res.header('X-CSRF-TOKEN');
    if (t) { setCsrfToken(t); }
  }

  function toError(res) {
    var body = res.data;
    var code = 'http_' + res.status;
    var message = genericMessage(res.status);
    if (body && body.error) {
      if (body.error.code) { code = String(body.error.code); }
      if (body.error.message) { message = String(body.error.message); }
    }
    return ApiError(res.status, code, message, parseRetryAfter(res.header('Retry-After')));
  }

  function refreshToken() {
    return viaFetch('GET', url('status'), {}).then(syncToken, function () { /* abaikan */ });
  }

  function request(method, path, opts, handle) {
    opts = opts || {};
    handle = handle || {};
    var csrfRetried = false;
    var fullUrl = url(path);

    function attempt() {
      var p = opts.formData ? viaXhr(method, fullUrl, opts, handle) : viaFetch(method, fullUrl, opts);
      return p.then(function (res) {
        syncToken(res);
        if (res.ok) { return res.data; }
        var err = toError(res);
        if (MUTATING[method] && err.status === 403 && err.code === 'csrf_failed' && !csrfRetried) {
          csrfRetried = true;
          return refreshToken().then(attempt);
        }
        throw err;
      });
    }
    return attempt();
  }

  function get(path) { return request('GET', path); }
  function post(path, json) { return request('POST', path, { json: json === undefined ? {} : json }); }
  function del(path) { return request('DELETE', path); }

  /* upload mengembalikan Promise dengan metode .abort(). */
  function upload(path, formData, onProgress) {
    var handle = {};
    var p = request('POST', path, { formData: formData, onProgress: onProgress }, handle);
    p.abort = function () { if (handle.xhr) { handle.xhr.abort(); } };
    return p;
  }

  global.YPApi = {
    get: get,
    post: post,
    del: del,
    upload: upload,
    url: url,
    csrfToken: csrfToken,
    setCsrfToken: setCsrfToken
  };
})(window);
