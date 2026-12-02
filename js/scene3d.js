/* The Santana Team: 3D architectural model (three.js r149, global build).
   Hero: finished model orbits slowly; visitors can drag it. Process: the house builds in five stages as you scroll. */
(function () {
  'use strict';
  // Load the 3D engine only after the page has appeared, so text and images come first.
  function loadScript(src) { return new Promise(function (ok, no) { var s = document.createElement('script'); s.src = src; s.onload = ok; s.onerror = no; document.head.appendChild(s); }); }
  // Devices without a graphics chip (and data-saver mode) keep the photo hero instead of a slow 3D model.
  function softwareOnly() {
    try {
      if (navigator.connection && navigator.connection.saveData) return true;
      var c = document.createElement('canvas'), gl = c.getContext('webgl') || c.getContext('experimental-webgl');
      if (!gl) return true;
      var ext = gl.getExtension('WEBGL_debug_renderer_info'), r = ext ? String(gl.getParameter(ext.UNMASKED_RENDERER_WEBGL)) : '';
      var lose = gl.getExtension('WEBGL_lose_context'); if (lose) lose.loseContext();
      return /swiftshader|llvmpipe|softpipe|software|basic render/i.test(r);
    } catch (e) { return true; }
  }
  function noScene() { document.documentElement.classList.add('no3d'); document.documentElement.classList.remove('has3d'); var c = document.getElementById('stage'); if (c) c.remove(); }
  function boot() {
    if (!/[?&]force3d/.test(location.search) && softwareOnly()) return noScene();
    loadScript('js/vendor/three.min.js').then(function () { return loadScript('js/vendor/room-env.js'); }).then(init).catch(noScene);
  }
  var idle = window.requestIdleCallback || function (f) { return setTimeout(f, 200); };
  if (document.readyState === 'complete') idle(boot, { timeout: 1500 }); else addEventListener('load', function () { idle(boot, { timeout: 1500 }); });
  window.__scene3d = Object.assign({ mode: 'hero', heroP: 0, procP: 0, drag: 0 }, window.__scene3d || {});

  function init() {
  var canvas = document.getElementById('stage');
  var state = window.__scene3d;
  function fail() { document.documentElement.classList.add('no3d'); if (canvas) canvas.remove(); window.__sceneReady = true; }
  if (!canvas || !window.THREE) return fail();
  var T = window.THREE;
  if (T.ColorManagement) T.ColorManagement.legacyMode = false; // treat brand hex colours as sRGB so navy stays navy
  var rm = matchMedia('(prefers-reduced-motion: reduce)').matches;
  var small = innerWidth < 900;
  var renderer;
  try { renderer = new T.WebGLRenderer({ canvas: canvas, antialias: !small || devicePixelRatio < 2, powerPreference: 'high-performance' }); } catch (e) { return fail(); }
  if (!renderer.getContext()) return fail();

  renderer.setPixelRatio(Math.min(devicePixelRatio, small ? 1.25 : 1.5));
  renderer.shadowMap.enabled = true;
  renderer.shadowMap.type = T.PCFSoftShadowMap;
  renderer.toneMapping = T.ACESFilmicToneMapping;
  renderer.toneMappingExposure = 1.05;
  renderer.outputEncoding = T.sRGBEncoding;

  var BG = new T.Color('#e8ebef');
  var scene = new T.Scene();
  scene.background = BG;
  scene.fog = new T.Fog(BG, 48, 100);
  if (window.RoomEnvironment) { var pm = new T.PMREMGenerator(renderer); scene.environment = pm.fromScene(new window.RoomEnvironment(), 0.04).texture; }
  var camera = new T.PerspectiveCamera(30, innerWidth / innerHeight, 0.1, 300);

  scene.add(new T.HemisphereLight('#ffffff', '#b9c1cc', 0.55));
  var sun = new T.DirectionalLight('#fff1dc', 2.1);
  sun.position.set(-14, 22, 12); sun.castShadow = true;
  sun.shadow.mapSize.set(small ? 1024 : 2048, small ? 1024 : 2048);
  Object.assign(sun.shadow.camera, { left: -18, right: 18, top: 18, bottom: -18, near: 1, far: 70 });
  sun.shadow.bias = -0.0004; sun.shadow.normalBias = 0.02; sun.shadow.radius = 6;
  scene.add(sun);

  // Brand palette: navy, muted gold, white stucco, warm limestone
  var M = {
    stucco: new T.MeshStandardMaterial({ color: '#fbfaf7', roughness: 0.85 }),
    stone: new T.MeshStandardMaterial({ color: '#e6dccb', roughness: 0.9 }),
    base: new T.MeshStandardMaterial({ color: '#dfe3e9', roughness: 0.95 }),
    conc: new T.MeshStandardMaterial({ color: '#cfd5dd', roughness: 0.9 }),
    navy: new T.MeshStandardMaterial({ color: '#00193b', roughness: 0.5, metalness: 0.2 }),
    gold: new T.MeshStandardMaterial({ color: '#b8965c', roughness: 0.35, metalness: 0.55 }),
    glass: new T.MeshStandardMaterial({ color: '#1d2a3d', roughness: 0.05, metalness: 0.85, envMapIntensity: 1.4 }),
    wood: new T.MeshStandardMaterial({ color: '#a7865a', roughness: 0.6 }),
    water: new T.MeshStandardMaterial({ color: '#8fb5c4', roughness: 0.03, metalness: 0.35 }),
    leaf: new T.MeshStandardMaterial({ color: '#d9dcd2', roughness: 0.9, flatShading: true }),
    olive: new T.MeshStandardMaterial({ color: '#c9cdbd', roughness: 0.9, flatShading: true }),
    line: new T.MeshBasicMaterial({ color: '#b8965c' })
  };

  var root = new T.Group(); scene.add(root);
  var shadowGround = new T.Mesh(new T.PlaneGeometry(200, 200), new T.ShadowMaterial({ opacity: 0.13 }));
  shadowGround.rotation.x = -Math.PI / 2; shadowGround.position.y = -0.62; shadowGround.receiveShadow = true; scene.add(shadowGround);

  function B(w, h, d, m, x, y, z, parent) { var o = new T.Mesh(new T.BoxGeometry(w, h, d), m); o.position.set(x, y, z); o.castShadow = o.receiveShadow = true; parent.add(o); return o; }

  // plinth: the architectural model base
  B(24, 0.6, 17, M.base, 0, -0.3, 0, root);
  B(24.2, 0.04, 17.2, M.navy, 0, -0.6, 0, root).receiveShadow = true;

  var stages = [];
  function stage(y) { var g = new T.Group(); g.position.y = y || 0; g.userData.y = y || 0; root.add(g); stages.push(g); return g; }

  // 1: site, foundation, property lines, drive
  var s1 = stage(0);
  B(15, 0.25, 9.4, M.conc, -0.5, 0.125, -1, s1);
  [[15.6, 0.05, -0.5, 3.9], [15.6, 0.05, -0.5, -5.9], [0.05, 9.8, -8.3, -1], [0.05, 9.8, 7.3, -1]].forEach(function (a) { var l = B(a[0], 0.02, a[1], M.line, a[2], 0.01, a[3], s1); l.castShadow = false; });
  B(3.2, 0.1, 5, M.stone, 5.4, 0.05, 6.2, s1);
  B(11, 0.12, 4.4, M.stone, -2.2, 0.06, 5.7, s1);

  // 2: ground floor (stucco + glass, garage wing)
  var s2 = stage(0.25);
  B(9.6, 3, 7, M.stucco, -2.4, 1.5, -1.4, s2);
  B(4.8, 3, 6, M.stucco, 5, 1.5, -1.9, s2);
  B(6.4, 2.6, 0.08, M.glass, -2.6, 1.4, 2.12, s2);
  B(3.6, 2.4, 0.1, M.navy, 5, 1.2, 1.12, s2);                 // garage door
  for (var gi = 0; gi < 5; gi++) B(3.62, 0.03, 0.12, M.gold, 5, 0.3 + gi * 0.45, 1.18, s2).castShadow = false;
  B(0.9, 2.3, 0.1, M.navy, 1.4, 1.15, 2.12, s2);              // front door (navy, as on the brand guide)
  B(0.08, 0.08, 0.12, M.gold, 1.7, 1.2, 2.2, s2);

  // 3: upper floor with gable ends (the logo's house shape)
  var s3 = stage(3.25);
  B(10.6, 0.3, 7.6, M.navy, -2.2, 0.15, -1.1, s3);              // floor slab / cantilever
  var UW = 8, UD = 6.2, UX = -2.4, UZ = -1.6, UH = 2.6;
  B(UW, UH, UD, M.stucco, UX, 0.3 + UH / 2, UZ, s3);
  B(5.6, 2, 0.08, M.glass, UX, 1.5, UZ + UD / 2 + 0.04, s3);
  B(0.08, 2, 3.6, M.glass, UX + UW / 2 + 0.04, 1.5, UZ, s3);
  var pitch = 0.62, hw = UW / 2, ridgeH = Math.tan(pitch) * hw;
  var tri = new T.Shape(); tri.moveTo(-hw, 0); tri.lineTo(hw, 0); tri.lineTo(0, ridgeH); tri.lineTo(-hw, 0);
  [UZ + UD / 2 - 0.15, UZ - UD / 2 - 0.01].forEach(function (z) {
    var g = new T.Mesh(new T.ExtrudeGeometry(tri, { depth: 0.16, bevelEnabled: false }), M.stucco);
    g.position.set(UX, 0.3 + UH, z); g.castShadow = g.receiveShadow = true; s3.add(g);
  });
  // balcony over the garage wing
  B(4.8, 0.12, 6, M.stone, 5, 0.06, -1.9, s3);
  var rail = B(4.8, 0.9, 0.05, new T.MeshStandardMaterial({ color: '#cfd6de', transparent: true, opacity: 0.35, roughness: 0.05 }), 5, 0.55, 1.08, s3); rail.castShadow = false;

  // 4: roof (navy gable with the gold corner from the logo), chimney, wood screen
  var s4 = stage(3.25 + 0.3 + UH);
  var over = 0.45, L = (hw + over) / Math.cos(pitch);
  [1, -1].forEach(function (sg) {
    var p = B(L, 0.2, UD + 0.7, M.navy, UX + sg * (hw + over) / 2, (hw - (hw + over) / 2) * Math.tan(pitch) + 0.1, UZ, s4);
    p.rotation.z = -sg * pitch;
  });
  var eave = B(0.5, 0.5, UD + 0.7, M.gold, UX + hw + over - 0.1, -0.12, UZ, s4); eave.rotation.z = -pitch;   // gold corner
  B(0.6, 1.6, 0.6, M.stucco, UX - 2.2, ridgeH * 0.55, UZ - 1.2, s4);
  B(0.72, 0.1, 0.72, M.navy, UX - 2.2, ridgeH * 0.55 + 0.85, UZ - 1.2, s4);
  for (var i = 0; i < 9; i++) B(0.1, 2.4, 0.4, M.wood, 3.1 + i * 0.22, -1.6, 0.9, s4);

  // 5: landscape, pool, palms, olive trees, sign
  var s5 = stage(0);
  B(7, 0.08, 2.6, M.water, -2.4, 0.13, 5.6, s5);
  B(7.4, 0.06, 3, M.stone, -2.4, 0.08, 5.6, s5);
  B(1.6, 0.18, 0.6, M.stucco, -7, 0.2, 6.1, s5); B(1.6, 0.18, 0.6, M.stucco, -7, 0.2, 5.1, s5);
  function olive(x, z, h, r) {
    var t = new T.Group(); var tr = new T.Mesh(new T.CylinderGeometry(0.06, 0.09, h, 6), M.navy); tr.position.y = h / 2; tr.castShadow = true; t.add(tr);
    var c = new T.Mesh(new T.IcosahedronGeometry(r, 1), M.olive); c.position.y = h + r * 0.4; c.scale.y = 0.8; c.castShadow = true; t.add(c); t.position.set(x, 0, z); s5.add(t);
  }
  olive(-10, -5, 2.8, 1.3); olive(-10.2, 1.6, 2.3, 1); olive(9.8, -5.6, 3, 1.3); olive(-9.4, 6.6, 2, 0.8);
  function palm(x, z, h) {
    var p = new T.Group(); var tr = new T.Mesh(new T.CylinderGeometry(0.07, 0.13, h, 6), M.navy); tr.position.y = h / 2; tr.castShadow = true; p.add(tr);
    for (var k = 0; k < 8; k++) { var l = new T.Mesh(new T.ConeGeometry(0.18, 2.4, 4), M.leaf); l.castShadow = false; var hold = new T.Group(); hold.position.y = h; hold.rotation.y = k / 8 * Math.PI * 2; l.rotation.z = -1.9; l.position.x = 1; l.position.y = -0.25; hold.add(l); p.add(hold); }
    p.position.set(x, 0, z); s5.add(p);
  }
  palm(-7.9, 3.6, 6); palm(9.6, 2.2, 5.2); palm(10.4, 5.8, 6.6);
  var sign = new T.Group();
  B(0.12, 2.4, 0.12, M.navy, 0, 1.2, 0, sign); B(1.9, 0.08, 0.08, M.navy, 0.9, 2.3, 0, sign);
  var tex = (function () {
    var c = document.createElement('canvas'); c.width = 640; c.height = 400; var x = c.getContext('2d');
    x.fillStyle = '#00193b'; x.fillRect(0, 0, 640, 400);
    x.save(); x.translate(40, 34); x.scale(1.45, 1.45); x.fillStyle = '#ffffff';
    var p1 = new Path2D('M0 27.4 37.5 0l25.96 18.97v11.17L37.5 11.54 10.1 31.73v9.38h48.31l-10.09 10.09H0Z'), p3 = new Path2D('M75 41.11v41.1H0V72.12h64.9V52.64h-9.37l11.54-11.53Z'), p2 = new Path2D('M63.46 18.97 75 27.4v10.82l-11.54-8.08Z');
    x.fill(p1); x.fill(p3); x.fillStyle = '#b8965c'; x.fill(p2); x.restore();
    x.fillStyle = '#ffffff'; x.textAlign = 'left';
    x.font = '600 22px Montserrat, Arial'; x.fillText('T H E', 176, 66);
    x.font = '400 64px Baskervville, Georgia'; x.fillText('Santana', 172, 124);
    x.font = '600 22px Montserrat, Arial'; x.fillText('T E A M', 176, 158);
    x.fillStyle = '#b8965c'; x.fillRect(0, 262, 640, 138);
    x.fillStyle = '#00193b'; x.textAlign = 'center'; x.font = 'italic 400 88px Baskervville, Georgia'; x.fillText('Sold', 320, 358);
    x.fillStyle = '#ffffff'; x.font = '500 24px Montserrat, Arial'; x.fillText('(626) 274-6590 · RE/MAX 2000 Realty', 320, 222);
    var t = new T.CanvasTexture(c); t.encoding = T.sRGBEncoding; t.anisotropy = 8; return t;
  })();
  var signMat = new T.MeshStandardMaterial({ map: tex, roughness: 0.6 });
  var board = new T.Mesh(new T.BoxGeometry(1.6, 1, 0.05), [M.navy, M.navy, M.navy, M.navy, signMat, signMat]);
  board.position.set(1.05, 1.68, 0); board.castShadow = true; sign.add(board);
  sign.position.set(7.4, 0, 7.4); sign.rotation.y = -0.35; s5.add(sign);

  // cameras
  function V(x, y, z) { return new T.Vector3(x, y, z); }
  var heroLook = V(0, 2.6, 0);
  var procCams = [
    { pos: V(4, 32, 16), look: V(0, 0, 1) },
    { pos: V(22, 11, 22), look: V(0, 1.6, 0) },
    { pos: V(-24, 12, 20), look: V(0, 3, 0) },
    { pos: V(-10, 7, 26), look: V(0, 4.5, 0) },
    { pos: V(20, 8, 26), look: V(0, 2.2, 2) },
    { pos: V(26, 15, 30), look: V(0, 2.6, 0) }
  ];

  var mouse = { x: 0, y: 0 }, sm = { x: 0, y: 0 };
  addEventListener('pointermove', function (e) { mouse.x = e.clientX / innerWidth - 0.5; mouse.y = e.clientY / innerHeight - 0.5; }, { passive: true });

  // drag to rotate the model in the hero
  var hero = document.getElementById('hero'), dragging = false, lastX = 0, vel = 0;
  if (hero) {
    hero.addEventListener('pointerdown', function (e) {
      if (e.target.closest('a,button,input,select,textarea') || state.mode !== 'hero') return;
      dragging = true; lastX = e.clientX; vel = 0; hero.classList.add('dragging');
    });
    addEventListener('pointermove', function (e) { if (!dragging) return; var dx = e.clientX - lastX; lastX = e.clientX; state.drag += dx * 0.006; vel = dx * 0.006; }, { passive: true });
    var end = function () { if (dragging) { dragging = false; hero.classList.remove('dragging'); } };
    addEventListener('pointerup', end); addEventListener('pointercancel', end);
  }

  function layout() {
    var w = innerWidth, h = innerHeight; small = w < 900;
    renderer.setSize(w, h, false); camera.aspect = w / h;
    if (!small) camera.setViewOffset(w, h, -w * 0.2, 0, w, h);
    else camera.setViewOffset(w, h, 0, h * 0.22, w, h);
    camera.updateProjectionMatrix();
  }
  addEventListener('resize', layout); layout();

  var ease = function (t) { return 1 - Math.pow(1 - t, 3); };
  var clamp01 = function (t) { return Math.max(0, Math.min(1, t)); };
  var camPos = V(0, 0, 0), camLook = V(0, 0, 0), curLook = heroLook.clone();
  var clock = new T.Clock();
  var tgtS = new T.Spherical(), curS = new T.Spherical().setFromVector3(V(26, 15, 30).multiplyScalar(1.4));
  var build = [1, 1, 1, 1, 1];

  var acc = 0, stopped = false, probe = { n: 0, t: 0, start: 0 };
  function tick(now) {
    if (stopped) return;
    requestAnimationFrame(tick);
    // safety: if this device draws the model too slowly, fall back to the photo
    if (probe.n < 40 && state.mode === 'hero' && !document.hidden) {
      if (!probe.start) probe.start = now; probe.n++;
      if (probe.n === 40 && (now - probe.start) / 40 > 70) { stopped = true; renderer.dispose(); return noScene(); }
    }
    var raw = clock.getDelta(), t = clock.elapsedTime;
    if (state.mode === 'off' || document.hidden) return;
    // while idling in the hero, 30 frames a second is plenty and saves battery
    acc += raw;
    if (state.mode === 'hero' && !dragging && acc < 1 / 31) return;
    var dt = Math.min(acc, 0.05); acc = 0;
    sm.x += (mouse.x - sm.x) * dt * 2.5; sm.y += (mouse.y - sm.y) * dt * 2.5;
    if (!dragging) { state.drag += vel; vel *= 0.94; }
    if (state.mode === 'hero') {
      build = [1, 1, 1, 1, 1];
      var a = state.heroP * 0.9 + (rm ? 0 : t * 0.03) + state.drag;
      var r = 40 + state.heroP * 6;
      camPos.set(Math.sin(0.72 + a) * r, 15 + state.heroP * 6, Math.cos(0.72 + a) * r);
      camLook.copy(heroLook);
    } else {
      var p = state.procP;
      build = stages.map(function (_, i) { return ease(clamp01((p * 5 - i) / 0.75)); });
      var n = procCams.length - 1, f = Math.min(p * n, n - 1e-4), i0 = Math.floor(f), k = f - i0; k = k * k * (3 - 2 * k);
      camPos.copy(procCams[i0].pos).lerp(procCams[i0 + 1].pos, k);
      camLook.copy(procCams[i0].look).lerp(procCams[i0 + 1].look, k);
      camPos.multiplyScalar(1.5);
    }
    if (small) camPos.multiplyScalar(1.6);
    camPos.x += sm.x * 3; camPos.y -= sm.y * 2;
    tgtS.setFromVector3(camPos);
    var kk = Math.min(dt * 3.5, 1), dth = tgtS.theta - curS.theta; dth = Math.atan2(Math.sin(dth), Math.cos(dth));
    curS.radius += (tgtS.radius - curS.radius) * kk; curS.phi += (tgtS.phi - curS.phi) * kk; curS.theta += dth * kk;
    curLook.lerp(camLook, kk);
    camera.position.setFromSpherical(curS); camera.lookAt(curLook);
    stages.forEach(function (g, i) { var e = build[i]; g.visible = e > 0.002; g.scale.set(1, Math.max(e, 0.001), 1); g.position.y = g.userData.y + (1 - e) * 2.5; });
    sign.rotation.y = -0.35 + Math.sin(t * 0.8) * 0.05;
    renderer.render(scene, camera);
  }
  requestAnimationFrame(tick);
  window.__sceneReady = true;
  requestAnimationFrame(function () { canvas.classList.add('on'); document.documentElement.classList.add('has3d'); });
  }
})();
