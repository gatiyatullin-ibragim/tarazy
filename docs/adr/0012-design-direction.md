# ADR-0012: Interface direction "Прибор" (instrument)

- Status: accepted (owner chose it on 2026-12-24)
- Date: 2026-12-24

## Context
Brief §10.7 asks for three genuinely different directions on the submission page before any component work.
Prototypes, screenshots and the comparison are in [docs/design/phase-1/](../design/phase-1/).

## Options
1. **A Прибор**: the test scale with graduations is the main element, the verdict is a large instrument reading.
2. **B Протокол**: a document; the verdict is a sentence, the scale illustrates it, details live in the margins.
3. **C Пульт**: a two-pane workbench, code beside a compact scale and a dense test log.

## Decision
A, with two borrowings:
- from B, a one-sentence plain-language summary under the verdict code, generated from the data
  ("Превышен лимит времени на тесте 34 из 40; с 28-го теста больше половины лимита");
- from C, wall time and share of the limit as columns in the test table.

Typography: **Geologica** for interface and headings, **Geist Mono** for code and numbers (both SIL OFL, Kazakh letters
verified, no reserved font names). Numbers outside code use Geologica with tabular figures.

## Price
- On phones the verdict and the scale fill the first screen; the code is far below. Phase 9 must test whether a
  collapsed scale on small screens is better.
- The scale is the identity of the product, so its rendering (SVG, animation, accessibility) has to be a carefully
  built shared component used on three scales: page, history row, scoreboard thumbnail.

## Revisit when
Usability checks with students (phase 9 manual pass, pilot in phase 10) show they do not read the scale, or that
the large readout slows them down during contests compared to a denser layout.
