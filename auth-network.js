/* Lightweight, dependency-free interactive network background for Afaq auth pages. */
(() => {
  'use strict';

  const canvas = document.getElementById('network-bg');
  if (!canvas || typeof canvas.getContext !== 'function') return;

  const ctx = canvas.getContext('2d', { alpha: true });
  if (!ctx) return;

  const reduceMotion = window.matchMedia &&
    window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  const coarsePointer = window.matchMedia &&
    window.matchMedia('(pointer: coarse)').matches;
  const pointer = { x: -10000, y: -10000, active: false };

  let width = 0;
  let height = 0;
  let dpr = 1;
  let nodes = [];
  let raf = 0;
  let lastFrame = 0;
  let running = !document.hidden;

  const rand = (min, max) => min + Math.random() * (max - min);

  function resize() {
    width = Math.max(1, window.innerWidth);
    height = Math.max(1, window.innerHeight);
    dpr = Math.min(window.devicePixelRatio || 1, 1.5);

    canvas.width = Math.round(width * dpr);
    canvas.height = Math.round(height * dpr);
    canvas.style.width = width + 'px';
    canvas.style.height = height + 'px';
    ctx.setTransform(dpr, 0, 0, dpr, 0, 0);

    const mobile = width < 700 || coarsePointer;
    const spacing = mobile ? 112 : 138;
    const baseCount = Math.min(
      mobile ? 42 : 88,
      Math.max(18, Math.round((width * height) / (spacing * spacing)))
    );

    // Reduce node population to about 70.7%; pair connections fall to roughly half.
    nodes = Array.from({ length: Math.round(baseCount * 3 * 0.7071) }, () => ({
      x: rand(0, width),
      y: rand(0, height),
      vx: rand(-0.20, 0.20),
      vy: rand(-0.20, 0.20),
      r: rand(3.6, 5.4)
    }));

    draw(0, true);
  }

  function draw(delta, staticFrame) {
    ctx.clearRect(0, 0, width, height);

    // A 0.7071 distance multiplier yields approximately half as many links
    // in a uniformly distributed 2D network, while preserving node count.
    const lineDensityScale = 0.7071;
    const connectionDistance = (width < 700 ? 108 : 132) * lineDensityScale;
    const mouseDistance = 158 * lineDensityScale;
    const step = staticFrame ? 0 : Math.min(delta / 16.67, 1.8);
    const mouseDistanceSquared = mouseDistance * mouseDistance;

    for (const node of nodes) {
      if (!staticFrame) {
        node.x += node.vx * step;
        node.y += node.vy * step;

        if (node.x < -8 || node.x > width + 8) node.vx *= -1;
        if (node.y < -8 || node.y > height + 8) node.vy *= -1;
      }
    }

    ctx.lineWidth = 2.7;

    for (let i = 0; i < nodes.length; i++) {
      const a = nodes[i];
      const ax = a.x - pointer.x;
      const ay = a.y - pointer.y;
      const aNearMouse = pointer.active && !coarsePointer &&
        (ax * ax + ay * ay < mouseDistanceSquared);

      for (let j = i + 1; j < nodes.length; j++) {
        const b = nodes[j];
        const dx = a.x - b.x;
        const dy = a.y - b.y;
        const distanceSquared = dx * dx + dy * dy;

        const bx = b.x - pointer.x;
        const by = b.y - pointer.y;
        const bNearMouse = pointer.active && !coarsePointer &&
          (bx * bx + by * by < mouseDistanceSquared);

        const nearMouse = aNearMouse || bNearMouse;
        const localDistance = nearMouse
          ? connectionDistance * 3
          : connectionDistance;

        if (distanceSquared < localDistance * localDistance) {
          const distance = Math.sqrt(distanceSquared);
          const alpha = (1 - distance / localDistance) * 0.28;

          ctx.strokeStyle = 'rgba(151,211,226,' + alpha.toFixed(3) + ')';
          ctx.beginPath();
          ctx.moveTo(a.x, a.y);
          ctx.lineTo(b.x, b.y);
          ctx.stroke();
        }
      }

      if (aNearMouse) {
        const distance = Math.sqrt(ax * ax + ay * ay);
        const alpha = (1 - distance / mouseDistance) * 0.9;

        ctx.save();
        ctx.strokeStyle = 'rgba(181,231,239,' + alpha.toFixed(3) + ')';
        ctx.lineWidth = 3.2;
        ctx.shadowColor = 'rgba(111,204,220,0.85)';
        ctx.shadowBlur = 12;
        ctx.beginPath();
        ctx.moveTo(a.x, a.y);
        ctx.lineTo(pointer.x, pointer.y);
        ctx.stroke();
        ctx.restore();
      }
    }

    for (const node of nodes) {
      ctx.beginPath();
      ctx.arc(node.x, node.y, node.r, 0, Math.PI * 2);
      ctx.fillStyle = 'rgba(74,184,199,0.58)';
      ctx.fill();
    }
  }

  function animate(now) {
    raf = 0;
    if (!running || reduceMotion) return;

    if (now - lastFrame >= 33) {
      draw(now - (lastFrame || now), false);
      lastFrame = now;
    }

    raf = window.requestAnimationFrame(animate);
  }

  function start() {
    if (!running || reduceMotion || raf) return;
    raf = window.requestAnimationFrame(animate);
  }

  function stop() {
    if (raf) window.cancelAnimationFrame(raf);
    raf = 0;
  }

  window.addEventListener('resize', resize, { passive: true });

  window.addEventListener('pointermove', (event) => {
    if (event.pointerType === 'touch' || coarsePointer) return;
    pointer.x = event.clientX;
    pointer.y = event.clientY;
    pointer.active = true;
  }, { passive: true });

  window.addEventListener('pointerleave', () => {
    pointer.active = false;
  }, { passive: true });

  document.addEventListener('visibilitychange', () => {
    running = !document.hidden;
    if (running) start();
    else stop();
  });

  resize();
  if (!reduceMotion) start();
})();
