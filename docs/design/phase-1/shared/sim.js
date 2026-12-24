/* Phase 1 prototype engine: one fictional demo submission, a replayable "live" judging timeline,
   and the test scale (brief 10.2) drawn as SVG. Plain script so the pages also work from file://.
   Screenshot mode: ?state=queued|compiling|running|done and &at=N (tests finished when state=running). */
(function () {
  "use strict";
  const TL = 1000; // ms, CPU time limit of the demo problem

  // CPU ms per test. Grows with input size; from test 27 the O(n^2) solution passes half the limit; test 34 exceeds it.
  const cpu = [3, 4, 3, 8, 12, 15, 21, 26, 30, 38, 45, 52, 61, 70, 84, 96, 110, 128, 140, 155,
    172, 190, 236, 281, 330, 402, 488, 571, 640, 705, 792, 866, 948, null, null, null, null, null, null, null];
  const failAt = 34;
  const tests = cpu.map((ms, k) => {
    const i = k + 1;
    const mem = +(3.1 + (38.1 * Math.min(i, failAt)) / failAt).toFixed(1);
    if (i < failAt) return { i, v: "OK", ms, mem, wall: Math.round(ms * 1.04 + 2) };
    if (i === failAt) return { i, v: "TLE", ms: TL, over: true, mem: 41.2, wall: 1007 };
    return { i, v: null, ms: null, mem: null }; // not run: stop on first failure
  });

  const source = [
    "#include <bits/stdc++.h>",
    "using namespace std;",
    "",
    "int main() {",
    "    ios::sync_with_stdio(false);",
    "    cin.tie(nullptr);",
    "    int n;",
    "    cin >> n;",
    "    vector<long long> w(n);",
    "    for (auto& x : w) cin >> x;",
    "",
    "    // best split point: |left - right| minimal",
    "    long long best = LLONG_MAX;",
    "    int at = 0;",
    "    for (int k = 1; k < n; ++k) {",
    "        long long left = 0, right = 0;",
    "        for (int j = 0; j < k; ++j) left += w[j];",
    "        for (int j = k; j < n; ++j) right += w[j];",
    "        if (llabs(left - right) < best) {",
    "            best = llabs(left - right);",
    "            at = k;",
    "        }",
    "    }",
    "    cout << at << ' ' << best << '\\n';",
    "}",
  ];

  const SUB = {
    id: "H4K9-2QXM",
    user: "Демо-студент 07",
    problem: { label: "C", title: "Балласт", context: "Практикум, неделя 7", tl: TL, ml: 256 },
    lang: "C++20, GCC",
    submitted: "24 дек 2026, 19:42:08",
    tz: "Алматы",
    source,
    tests,
    failAt,
    passed: failAt - 1,
    total: tests.length,
    peakMem: 41.2,
    maxOkMs: Math.max(...tests.filter((t) => t.v === "OK").map((t) => t.ms)),
    slowFrom: tests.find((t) => t.v === "OK" && t.ms >= TL / 2).i,
  };

  const VERDICT = {
    OK: { ru: "Принято", short: "OK" },
    WA: { ru: "Неверный ответ", short: "WA" },
    TLE: { ru: "Превышен лимит времени", short: "TLE" },
    MLE: { ru: "Превышен лимит памяти", short: "MLE" },
    RE: { ru: "Ошибка выполнения", short: "RE" },
    CE: { ru: "Ошибка компиляции", short: "CE" },
    IE: { ru: "Сбой платформы, не засчитывается", short: "IE" },
  };

  const nbsp = "\u202f"; // narrow no-break space: digit groups without a digit-wide gap in mono
  const fmt = {
    ms: (v) => (v == null ? "—" : String(v).replace(/\B(?=(\d{3})+(?!\d))/g, nbsp)),
    mib: (v) => (v == null ? "—" : String(v).replace(".", ",")),
    pct: (v) => Math.round(v * 100) + "%",
  };

  /* --------------------------------------------------------------- live timeline */
  function params() {
    const q = new URLSearchParams(location.search);
    return { state: q.get("state"), at: q.has("at") ? +q.get("at") : null };
  }

  // A snapshot every renderer understands.
  function snapshot(phase, done, queuePos) {
    return {
      phase, // queued | compiling | running | done
      queuePos,
      done, // number of finished tests
      tests: tests.map((t, k) => {
        if (k < done) return t;
        if (k === done && phase === "running") return { i: t.i, v: "run" };
        return { i: t.i, v: null };
      }),
    };
  }

  function run(render, opts) {
    opts = opts || {};
    const p = params();
    let timers = [];
    const clear = () => { timers.forEach(clearTimeout); timers = []; };
    const reduced = matchMedia("(prefers-reduced-motion: reduce)").matches;

    function fixed() {
      if (p.state === "queued") return render(snapshot("queued", 0, 2), true);
      if (p.state === "compiling") return render(snapshot("compiling", 0, 0), true);
      if (p.state === "running") return render(snapshot("running", Math.min(p.at ?? 20, failAt - 1), 0), true);
      return render(snapshot("done", failAt, 0), true);
    }

    function play() {
      clear();
      let t = 0;
      const at = (ms, fn) => timers.push(setTimeout(fn, (t += ms)));
      render(snapshot("queued", 0, 2), false);
      at(500, () => render(snapshot("queued", 0, 1), false));
      at(500, () => render(snapshot("compiling", 0, 0), false));
      at(1300, () => render(snapshot("running", 0, 0), false));
      for (let k = 0; k < failAt; k++) {
        const ms = tests[k].ms;
        at(70 + ms * 0.33, () => render(snapshot(k + 1 >= failAt ? "done" : "running", k + 1, 0), false));
      }
    }

    if (p.state || opts.still || reduced) fixed(); else play();
    return { replay: () => (reduced ? fixed() : play()) };
  }

  /* --------------------------------------------------------------- the test scale */
  // svg: <svg> element. o: { h: drawing height px, axis: bool, labels: bool, tick: stroke px, gap: min px }
  function scale(svg, o) {
    o = Object.assign({ h: 120, axis: true, labels: true, tick: 2, pad: 0 }, o || {});
    const NS = "http://www.w3.org/2000/svg";
    let last = null;
    const el = (n, a) => { const e = document.createElementNS(NS, n); for (const k in a) e.setAttribute(k, a[k]); return e; };

    function draw(state) {
      last = state || last;
      if (!last) return;
      const W = svg.clientWidth || 600;
      const top = o.labels ? 22 : 6;
      const axisW = o.axis ? 54 : 0;
      const H = o.h;
      const base = top + H;
      const totalH = base + (o.labels ? 26 : 6);
      svg.setAttribute("viewBox", `0 0 ${W} ${totalH}`);
      svg.setAttribute("height", totalH);
      svg.replaceChildren();
      const n = last.tests.length;
      const x0 = axisW + o.pad, x1 = W - o.pad - 4;
      const step = (x1 - x0) / n;
      const y = (ms) => base - (Math.min(ms, TL) / TL) * H;

      // graduations: limit line and quarters, brass
      if (o.axis) {
        [0.25, 0.5, 0.75].forEach((f) => {
          svg.append(el("line", { x1: axisW - 8, x2: axisW - 2, y1: y(TL * f), y2: y(TL * f), stroke: "var(--brass)", "stroke-width": 1 }));
          const t = el("text", { x: axisW - 12, y: y(TL * f) + 4, "text-anchor": "end", class: "sc-ax" });
          t.textContent = fmt.ms(TL * f); svg.append(t);
        });
        const t = el("text", { x: axisW - 12, y: y(TL) + 4, "text-anchor": "end", class: "sc-ax sc-ax-lim" });
        t.textContent = fmt.ms(TL); svg.append(t);
      }
      svg.append(el("line", { x1: axisW - 8, x2: x1, y1: y(TL), y2: y(TL), stroke: "var(--brass)", "stroke-width": 1, "stroke-dasharray": "2 3" }));
      svg.append(el("line", { x1: x0, x2: x1, y1: base + 0.5, y2: base + 0.5, stroke: "var(--line)", "stroke-width": 1 }));

      last.tests.forEach((t, k) => {
        const x = x0 + step * k + step / 2;
        if (t.v === null) {
          svg.append(el("circle", { cx: x, cy: base - 3, r: Math.max(1.2, o.tick * 0.7), fill: "var(--pending)" }));
          return;
        }
        if (t.v === "run") {
          // active mark: brass wedge under the baseline
          svg.append(el("path", { d: `M${x - 4} ${base + 9} L${x + 4} ${base + 9} L${x} ${base + 3} Z`, fill: "var(--brass)", class: "sc-active" }));
          svg.append(el("circle", { cx: x, cy: base - 3, r: Math.max(1.2, o.tick * 0.7), fill: "var(--brass)" }));
          return;
        }
        const g = el("g", { class: "sc-tick" });
        g.style.setProperty("--d", "0ms");
        if (t.v === "OK") {
          g.append(el("line", { x1: x, x2: x, y1: base, y2: Math.min(y(t.ms), base - 3), stroke: "var(--brass)", "stroke-width": o.tick, "stroke-linecap": "butt" }));
        } else if (t.v === "TLE") {
          // reaches past the limit and is capped: "hit the ceiling"
          g.append(el("line", { x1: x, x2: x, y1: base, y2: y(TL) - 8, stroke: "var(--tle)", "stroke-width": o.tick + 1 }));
          g.append(el("line", { x1: x - 5, x2: x + 5, y1: y(TL) - 8, y2: y(TL) - 8, stroke: "var(--tle)", "stroke-width": 2 }));
        }
        svg.append(g);
      });

      if (o.labels) {
        // numbers under the scale: first, every 10th, last
        last.tests.forEach((t, k) => {
          if (!(t.i === 1 || t.i % 10 === 0)) return;
          const tx = el("text", { x: x0 + step * k + step / 2, y: base + 20, "text-anchor": "middle", class: "sc-n" });
          tx.textContent = t.i; svg.append(tx);
        });
        const fail = last.tests.find((t) => t.v && t.v !== "OK" && t.v !== "run");
        if (fail) {
          const k = fail.i - 1, x = x0 + step * k + step / 2;
          const nearEnd = x > W - 120;
          const tx = el("text", { x: nearEnd ? x - 10 : x, y: top - 8, "text-anchor": nearEnd ? "end" : "middle", class: "sc-fail" });
          tx.textContent = `${fail.v} · тест ${fail.i}`; svg.append(tx);
        }
      }
    }
    const ro = new ResizeObserver(() => draw());
    ro.observe(svg);
    return { draw };
  }

  window.T = { SUB, VERDICT, TL, fmt, run, scale };
})();
