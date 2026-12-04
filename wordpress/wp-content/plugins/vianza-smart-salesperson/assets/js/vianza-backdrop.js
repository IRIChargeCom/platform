(function (window) {
  'use strict';

  function clampByte(v) {
    return v < 0 ? 0 : (v > 255 ? 255 : Math.round(v));
  }

  function hasTransparentCorners(d, w, h) {
    var patch = 4;
    var corners = [
      [0, 0],
      [Math.max(0, w - patch), 0],
      [0, Math.max(0, h - patch)],
      [Math.max(0, w - patch), Math.max(0, h - patch)]
    ];
    var total = 0;
    var transparent = 0;
    for (var c = 0; c < corners.length; c++) {
      var sx = corners[c][0];
      var sy = corners[c][1];
      for (var dy = 0; dy < patch && sy + dy < h; dy++) {
        for (var dx = 0; dx < patch && sx + dx < w; dx++) {
          total++;
          if (d[((sy + dy) * w + (sx + dx)) * 4 + 3] < 245) {
            transparent++;
          }
        }
      }
    }
    return total > 0 && (transparent / total) >= 0.45;
  }

  function median(arr) {
    if (!arr.length) return 255;
    arr.sort(function (a, b) { return a - b; });
    return arr[Math.floor(arr.length / 2)];
  }

  function detectBackdropColor(d, w, h) {
    var rs = [], gs = [], bs = [];
    function samplePoint(x, y) {
      x = Math.max(0, Math.min(w - 1, Math.round(x)));
      y = Math.max(0, Math.min(h - 1, Math.round(y)));
      var o = (y * w + x) * 4;
      if (d[o + 3] >= 245) {
        rs.push(d[o]);
        gs.push(d[o + 1]);
        bs.push(d[o + 2]);
      }
    }

    for (var dy = 0; dy < 5; dy++) {
      for (var dx = 0; dx < 5; dx++) {
        samplePoint(dx, dy);
        samplePoint(w - 1 - dx, dy);
      }
    }

    [0.15, 0.3, 0.7, 0.85].forEach(function (rx) {
      samplePoint(w * rx, 1);
      samplePoint(w * rx, 3);
    });

    [0.15, 0.3, 0.45].forEach(function (ry) {
      samplePoint(1, h * ry);
      samplePoint(w - 2, h * ry);
    });

    return {
      r: median(rs),
      g: median(gs),
      b: median(bs)
    };
  }

  function smartRemove(ctx, w, h, thr) {
    var imgData = ctx.getImageData(0, 0, w, h);
    var d = imgData.data;

    if (hasTransparentCorners(d, w, h)) {
      return false;
    }

    var bgCol = detectBackdropColor(d, w, h);
    var sens = Math.max(4, 255 - (Number(thr) || 235));
    var coreTol = Math.max(14, sens * 1.9);
    var coreTolSq = coreTol * coreTol;
    var bottomTolSq = (coreTol * 0.85) * (coreTol * 0.85);

    var total = w * h;
    var vis = new Uint8Array(total);
    var bg = new Uint8Array(total);
    var st = new Int32Array(total);
    var sp = 0;

    function distSq(i) {
      var o = i * 4;
      if (d[o + 3] === 0) return 0;
      var dr = d[o] - bgCol.r;
      var dg = d[o + 1] - bgCol.g;
      var db = d[o + 2] - bgCol.b;
      return dr * dr + dg * dg + db * db;
    }

    function push(x, y, maxSq) {
      if (x < 0 || x >= w || y < 0 || y >= h) return;
      var idx = y * w + x;
      if (!vis[idx] && distSq(idx) <= maxSq) {
        vis[idx] = 1;
        bg[idx] = 1;
        st[sp++] = idx;
      }
    }

    for (var x = 0; x < w; x++) {
      push(x, 0, coreTolSq);
      push(x, h - 1, bottomTolSq);
    }
    for (var y = 0; y < h; y++) {
      push(0, y, coreTolSq);
      push(w - 1, y, coreTolSq);
    }

    while (sp > 0) {
      var i = st[--sp];
      var px = i % w;
      var py = (i - px) / w;
      if (px > 0) push(px - 1, py, coreTolSq);
      if (px + 1 < w) push(px + 1, py, coreTolSq);
      if (py > 0) push(px, py - 1, coreTolSq);
      if (py + 1 < h) push(px, py + 1, coreTolSq);
    }

    for (var j = 0; j < total; j++) {
      if (bg[j]) d[j * 4 + 3] = 0;
    }

    // Edge feathering + backdrop color decontamination on 1px silhouette boundary
    var featherMin = coreTol * 0.85;
    var featherMax = coreTol * 1.55;
    var span = Math.max(1, featherMax - featherMin);

    for (var py2 = 1; py2 < h - 1; py2++) {
      for (var px2 = 1; px2 < w - 1; px2++) {
        var idx2 = py2 * w + px2;
        if (bg[idx2]) continue;
        var o2 = idx2 * 4;
        if (d[o2 + 3] === 0) continue;

        var bgNeighbors =
          bg[idx2 - 1] + bg[idx2 + 1] +
          bg[idx2 - w] + bg[idx2 + w] +
          bg[idx2 - w - 1] + bg[idx2 - w + 1] +
          bg[idx2 + w - 1] + bg[idx2 + w + 1];

        if (bgNeighbors === 0) continue;

        var dist = Math.sqrt(distSq(idx2));
        if (dist < featherMax) {
          var t = Math.max(0, Math.min(1, (dist - featherMin) / span));
          var newA = Math.round(d[o2 + 3] * (0.18 + 0.82 * t));
          if (t < 0.95 && newA > 20) {
            var a = newA / 255;
            var denom = Math.max(0.35, a);
            d[o2]     = clampByte((d[o2]     - (1 - a) * bgCol.r * 0.55) / denom);
            d[o2 + 1] = clampByte((d[o2 + 1] - (1 - a) * bgCol.g * 0.55) / denom);
            d[o2 + 2] = clampByte((d[o2 + 2] - (1 - a) * bgCol.b * 0.55) / denom);
          }
          d[o2 + 3] = newA;
        } else if (bgNeighbors >= 3) {
          d[o2 + 3] = Math.round(d[o2 + 3] * 0.82);
        }
      }
    }

    ctx.putImageData(imgData, 0, 0);
    return true;
  }

  window.VianzaBackdrop = {
    smartRemove: smartRemove
  };
})(window);
