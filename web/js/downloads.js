// CATio — виджет загрузок. Цвета: 9 базовых var(--...), блок :root в css-файлах
(function () {
  if (!window.IS_CLIENT) return;
  var box = document.getElementById('side-dl-status');
  if (!box) {
    box = document.createElement('div');
    box.id = 'side-dl-status';
    box.style.cssText = 'position:fixed;left:16px;bottom:16px;width:300px;z-index:9999;';
    document.body.appendChild(box);
  }
  var rows = {};
  function fmtMb(b) { return (b / 1048576).toFixed(1) + ' МБ'; }
  function row(gameId) {
    if (rows[gameId]) return rows[gameId];
    var el = document.createElement('div');
    el.style.cssText = 'background:var(--graphite-light);border:1px solid var(--graphite-dark);border-radius:8px;' +
      'padding:10px 12px;margin-top:8px;color:var(--chrome);font-size:12px;font-family:inherit;';
    el.innerHTML =
      '<div style="display:flex;justify-content:space-between;margin-bottom:6px">' +
        '<b>Игра #' + gameId + '</b><span class="st">Подключение…</span></div>' +
      '<div style="height:4px;background:var(--graphite-dark);border-radius:2px;overflow:hidden">' +
        '<div class="bar" style="height:100%;width:0%;background:var(--rust);transition:width .25s"></div></div>' +
      '<div class="inf" style="margin-top:6px;color:var(--chrome-dark)"></div>' +
      '<div style="margin-top:6px;display:flex;gap:8px">' +
        '<button class="pp" style="flex:1;background:var(--graphite-dark);border:0;border-radius:6px;color:var(--chrome);padding:4px;cursor:pointer">Пауза</button>' +
        '<button class="cc" style="flex:1;background:var(--graphite-dark);border:0;border-radius:6px;color:var(--chrome);padding:4px;cursor:pointer">Отмена</button></div>';
    el.querySelector('.pp').onclick = function () {
      var paused = el.querySelector('.pp').textContent === 'Продолжить';
      catioDownload({ action: paused ? 'resume' : 'pause', gameId: gameId });
    };
    el.querySelector('.cc').onclick = function () { catioDownload({ action: 'cancel', gameId: gameId }); };
    box.appendChild(el);
    rows[gameId] = el;
    return el;
  }
  window.catioProgress = function (d) {
    var el = row(d.gameId);
    var pct = d.total > 0 ? Math.min(100, d.done * 100 / d.total) : 0;
    el.querySelector('.bar').style.width = pct + '%';
    el.querySelector('.st').textContent = 'Загрузка ' + pct.toFixed(0) + '%';
    el.querySelector('.inf').textContent = fmtMb(d.done) + ' / ' + fmtMb(d.total) + ' · ' + (d.speed / 1048576).toFixed(1) + ' МБ/с';
    el.querySelector('.pp').textContent = 'Пауза';
  };
  window.catioDownloadPaused = function (d) {
    var el = row(d.gameId);
    el.querySelector('.st').textContent = 'Пауза';
    el.querySelector('.pp').textContent = 'Продолжить';
  };
  window.catioDownloadDone = function (d) {
    var el = row(d.gameId);
    el.querySelector('.st').textContent = 'Сохранено';
    el.querySelector('.bar').style.width = '100%';
    el.querySelector('.inf').textContent = 'Файл: ' + d.dest;
    el.querySelector('.pp').style.display = 'none';
    el.querySelector('.cc').textContent = 'Закрыть';
    el.querySelector('.cc').onclick = function () { el.remove(); delete rows[d.gameId]; };
  };
  window.catioDownloadError = function (d) {
    var el = row(d.gameId);
    el.querySelector('.st').textContent = 'Ошибка: ' + (d.error || 'сеть');
    el.querySelector('.pp').style.display = 'none';
    el.querySelector('.cc').textContent = 'Закрыть';
    el.querySelector('.cc').onclick = function () { el.remove(); delete rows[d.gameId]; };
  };
  window.catioDownloadCancelled = function (d) { row(d.gameId).remove(); delete rows[d.gameId]; };
  window.catioStartDownload = function (gameId) {
    fetch('api/builds.php?action=latest&game_id=' + gameId)
      .then(function (r) { return r.json(); })
      .then(function (j) {
        if (!j.ok) { window.catioDownloadError({ gameId: gameId, error: j.error || 'API' }); return; }
        row(gameId).querySelector('.st').textContent = 'Загрузка 0%';
        catioDownload({ action: 'start', gameId: gameId, url: j.build.archive_url });
      })
      .catch(function () { window.catioDownloadError({ gameId: gameId, error: 'API' }); });
  };
  if (location.search.indexOf('dltest=1') >= 0) setTimeout(function () { catioStartDownload(1); }, 1500);
})();
