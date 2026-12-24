{{--
    The look of the two dashboards (admin.dashboard and admin.dashboard-teacher).

    Laid out like a day book, the register a school office keeps: the date in
    the margin of a ruled page, a greeting, then what the day holds. Plain CSS
    scoped to .et-dash, so it needs no asset build and touches nothing else.
--}}
<style>
    .et-dash {
        --et-ink: #1e293b;
        --et-ink-2: #334155;
        --et-muted: #64748b;
        --et-faint: #94a3b8;
        --et-line: #e2e8f0;
        --et-rule: #eef2f6;
        --et-surface: #ffffff;
        --et-tint: #f6f8fa;
        --et-accent: #0f766e;
        --et-accent-tint: #e6f3f1;
        --et-margin: #e8b54a;
        --et-good: #047857;
        --et-good-tint: #e7f6ef;
        --et-warn: #92400e;
        --et-warn-tint: #fdf3e1;
        --et-bad: #b91c1c;
        --et-bad-tint: #fdecec;
        --et-serif: ui-serif, Georgia, Cambria, "Times New Roman", serif;
        --et-radius: 12px;
        color: var(--et-ink-2);
        font-variant-numeric: tabular-nums;
    }
    .et-dash > * + * { margin-top: 24px; }
    .et-dash a:focus-visible, .et-dash button:focus-visible { outline: 2px solid var(--et-accent); outline-offset: 2px; border-radius: 6px; }

    /* ── Masthead: the day book's page head ── */
    .et-mast {
        position: relative; overflow: hidden;
        display: grid; grid-template-columns: auto 1fr auto; gap: 0 28px; align-items: center;
        padding: 24px 26px;
        background-color: var(--et-surface);
        /* Ruled faintly, like a register page, with its margin line. */
        background-image:
            linear-gradient(to right, transparent 107px, var(--et-margin) 107px, var(--et-margin) 108px, transparent 108px),
            repeating-linear-gradient(to bottom, transparent 0, transparent 31px, var(--et-rule) 31px, var(--et-rule) 32px);
        border: 1px solid var(--et-line); border-radius: var(--et-radius);
    }
    .et-date { width: 82px; text-align: center; line-height: 1; color: var(--et-ink); }
    .et-date-day { display: block; font-family: var(--et-serif); font-size: 54px; letter-spacing: -1px; }
    .et-date-week { display: block; margin-top: 6px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .12em; color: var(--et-muted); }
    .et-date-month { display: block; margin-top: 3px; font-size: 12px; color: var(--et-muted); }
    .et-mast-main { min-width: 0; padding-left: 8px; }
    .et-eyebrow { margin: 0 0 6px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .14em; color: var(--et-muted); }
    .et-greet { margin: 0; font-family: var(--et-serif); font-weight: 400; font-size: 30px; line-height: 1.15; color: var(--et-ink); text-wrap: balance; }
    .et-lede { margin: 8px 0 0; max-width: 64ch; font-size: 15px; line-height: 1.55; color: var(--et-ink-2); }
    .et-lede strong { color: var(--et-ink); font-weight: 600; }
    .et-lede a { color: var(--et-accent); text-decoration: underline; }
    .et-mast-side { display: flex; flex-direction: column; align-items: flex-end; gap: 8px; text-align: right; }
    .et-chip { display: inline-flex; align-items: center; gap: 6px; padding: 5px 11px; border-radius: 999px; font-size: 12px; font-weight: 600; background: var(--et-tint); color: var(--et-ink); border: 1px solid var(--et-line); white-space: nowrap; }
    .et-chip.warn { background: var(--et-warn-tint); color: var(--et-warn); border-color: #f3dcae; }
    .et-chip a { color: inherit; text-decoration: underline; }
    @media (max-width: 767.98px) {
        .et-mast { grid-template-columns: auto 1fr; padding: 18px 16px; background-image:
            linear-gradient(to right, transparent 83px, var(--et-margin) 83px, var(--et-margin) 84px, transparent 84px),
            repeating-linear-gradient(to bottom, transparent 0, transparent 31px, var(--et-rule) 31px, var(--et-rule) 32px); }
        .et-date { width: 62px; }
        .et-date-day { font-size: 40px; }
        .et-greet { font-size: 23px; }
        .et-mast-side { grid-column: 1 / -1; flex-direction: row; flex-wrap: wrap; justify-content: flex-start; margin-top: 14px; }
    }

    /* ── Sections and panels ── */
    .et-section-head { display: flex; align-items: baseline; justify-content: space-between; gap: 12px; margin: 0 2px 12px; }
    .et-section-title { margin: 0; font-family: var(--et-serif); font-weight: 400; font-size: 21px; color: var(--et-ink); }
    .et-note { font-size: 13px; color: var(--et-muted); }
    .et-row { display: flex; flex-wrap: wrap; gap: 20px; align-items: stretch; }
    .et-row > * { flex: 1 1 340px; min-width: 0; }
    .et-row > .et-wide { flex-grow: 1.7; }
    .et-panel { background: var(--et-surface); border: 1px solid var(--et-line); border-radius: var(--et-radius); display: flex; flex-direction: column; overflow: hidden; }
    .et-panel-head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px 12px; padding: 14px 20px 12px; border-bottom: 1px solid var(--et-rule); }
    .et-panel-title { margin: 0; font-size: 15px; font-weight: 700; color: var(--et-ink); }
    .et-link { font-size: 13px; font-weight: 600; color: var(--et-accent); white-space: nowrap; }
    .et-link:hover { text-decoration: underline; }
    .et-empty { display: flex; align-items: center; gap: 10px; padding: 18px 20px; color: var(--et-muted); font-size: 14px; }
    .et-empty svg { flex-shrink: 0; width: 18px; height: 18px; color: var(--et-good); }

    /* ── Waiting on you ── */
    .et-todo { list-style: none; margin: 0; padding: 4px 0; }
    .et-todo a { display: grid; grid-template-columns: 50px 1fr auto; align-items: center; gap: 14px; padding: 11px 20px; color: inherit; transition: background-color .15s; }
    .et-todo a:hover { background: var(--et-tint); }
    .et-todo li + li a { border-top: 1px solid var(--et-rule); }
    .et-count { display: inline-flex; justify-content: center; min-width: 42px; padding: 5px 8px; border-radius: 8px; font-size: 16px; font-weight: 700; background: var(--et-accent-tint); color: var(--et-accent); }
    .et-count.warn { background: var(--et-warn-tint); color: var(--et-warn); }
    .et-count.bad { background: var(--et-bad-tint); color: var(--et-bad); }
    .et-todo-label { display: block; font-size: 14px; font-weight: 600; color: var(--et-ink); }
    .et-todo-note { display: block; margin-top: 1px; font-size: 13px; color: var(--et-muted); }
    .et-chev { width: 14px; height: 14px; color: var(--et-faint); }

    /* ── Figures ── */
    .et-figures { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 20px; }
    .et-figure { display: block; padding: 18px 20px; background: var(--et-surface); border: 1px solid var(--et-line); border-radius: var(--et-radius); color: inherit; transition: border-color .15s; }
    a.et-figure:hover { border-color: #b8d8d3; }
    .et-figure-label { margin: 0; font-size: 12px; font-weight: 700; text-transform: uppercase; letter-spacing: .08em; color: var(--et-muted); }
    .et-figure-value { margin: 10px 0 2px; font-size: 30px; font-weight: 700; line-height: 1.1; color: var(--et-ink); letter-spacing: -.5px; }
    .et-figure-value small { font-size: 15px; font-weight: 600; color: var(--et-muted); letter-spacing: 0; }
    .et-figure-value.is-blank { color: var(--et-faint); }
    .et-figure-sub { margin: 0; font-size: 13px; color: var(--et-muted); line-height: 1.5; }
    .et-figure-sub b { color: var(--et-ink-2); font-weight: 600; }
    .et-meter { display: flex; height: 8px; margin: 12px 0 8px; border-radius: 99px; overflow: hidden; background: var(--et-rule); gap: 2px; }
    .et-meter span { display: block; height: 100%; }
    .et-meter .good { background: var(--et-good); }
    .et-meter .bad { background: var(--et-bad); }
    .et-meter .accent { background: var(--et-accent); }
    .et-key { display: flex; flex-wrap: wrap; gap: 4px 14px; margin-top: 6px; font-size: 13px; color: var(--et-muted); }
    .et-key span::before { content: ''; display: inline-block; width: 8px; height: 8px; margin-right: 6px; border-radius: 2px; }
    .et-key .good::before { background: var(--et-good); }
    .et-key .bad::before { background: var(--et-bad); }

    /* ── Lists: notices, events, periods ── */
    .et-list { list-style: none; margin: 0; padding: 4px 0; }
    .et-list > li { padding: 12px 20px; }
    .et-list > li + li { border-top: 1px solid var(--et-rule); }
    .et-item-title { font-size: 14px; font-weight: 600; color: var(--et-ink); }
    .et-item-text { margin: 3px 0 0; font-size: 13px; line-height: 1.5; color: var(--et-muted); }
    .et-when { font-size: 12px; color: var(--et-faint); white-space: nowrap; }
    .et-cal { display: grid; grid-template-columns: 44px 1fr auto; gap: 12px; align-items: start; }
    .et-cal-date { padding: 5px 0; border-radius: 8px; text-align: center; background: var(--et-tint); border: 1px solid var(--et-line); line-height: 1; }
    .et-cal-date b { display: block; font-family: var(--et-serif); font-weight: 400; font-size: 19px; color: var(--et-ink); }
    .et-cal-date span { font-size: 10px; text-transform: uppercase; letter-spacing: .08em; color: var(--et-muted); }
    .et-pill { display: inline-block; padding: 1px 8px; border-radius: 99px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; vertical-align: 1px; }
    .et-pill.good { background: var(--et-good-tint); color: var(--et-good); }
    .et-pill.accent { background: var(--et-accent-tint); color: var(--et-accent); }
    .et-pill.quiet { background: var(--et-tint); color: var(--et-muted); }
    .et-pill.warn { background: var(--et-warn-tint); color: var(--et-warn); }

    /* ── Get to work ── */
    .et-actions { display: grid; grid-template-columns: repeat(auto-fill, minmax(170px, 1fr)); gap: 12px; }
    .et-action { display: flex; align-items: center; gap: 12px; padding: 14px 16px; background: var(--et-surface); border: 1px solid var(--et-line); border-radius: var(--et-radius); font-size: 14px; font-weight: 600; color: var(--et-ink); transition: border-color .15s, background-color .15s; }
    .et-action:hover { border-color: #b8d8d3; background: #fbfdfc; }
    .et-action svg { flex-shrink: 0; width: 22px; height: 22px; color: var(--et-accent); }

    /* ── A teacher's day ── */
    .et-timeline { list-style: none; margin: 0; padding: 8px 0; }
    .et-period { display: grid; grid-template-columns: 64px 18px 1fr; gap: 0 14px; padding: 10px 20px; }
    .et-period-time { text-align: right; line-height: 1.3; }
    .et-period-time b { display: block; font-size: 15px; color: var(--et-ink); }
    .et-period-time span { font-size: 12px; color: var(--et-muted); }
    .et-node { position: relative; }
    .et-node::before { content: ''; position: absolute; left: 8px; top: 0; bottom: -20px; width: 2px; background: var(--et-rule); }
    .et-period:last-child .et-node::before { display: none; }
    .et-node::after { content: ''; position: absolute; left: 3px; top: 5px; width: 12px; height: 12px; border-radius: 50%; background: var(--et-surface); border: 2px solid var(--et-faint); }
    .et-period.is-now .et-node::after { background: var(--et-good); border-color: var(--et-good); box-shadow: 0 0 0 4px var(--et-good-tint); }
    .et-period.is-next .et-node::after { border-color: var(--et-accent); background: var(--et-accent-tint); }
    .et-period.is-done { opacity: .6; }
    .et-period-title { margin: 0; font-size: 15px; font-weight: 600; color: var(--et-ink); }
    .et-code { display: inline-block; margin-right: 6px; padding: 1px 7px; border-radius: 5px; font-size: 12px; font-weight: 700; background: var(--et-tint); border: 1px solid var(--et-line); color: var(--et-ink); }
    .et-period-meta { margin: 3px 0 0; font-size: 13px; color: var(--et-muted); }

    .et-duty a { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 10px 20px; color: inherit; border-top: 1px solid var(--et-rule); }
    .et-duty a:hover { background: var(--et-tint); }
    .et-duty-name { padding: 12px 20px 8px; font-size: 14px; font-weight: 700; color: var(--et-ink); }
    .et-duty-name span { font-weight: 400; color: var(--et-muted); }
    .et-duty + .et-duty { border-top: 1px solid var(--et-line); }

    .et-trio { display: grid; grid-template-columns: repeat(3, 1fr); background: var(--et-surface); border: 1px solid var(--et-line); border-radius: var(--et-radius); }
    .et-trio > * { padding: 14px 10px; text-align: center; color: inherit; }
    .et-trio > * + * { border-left: 1px solid var(--et-rule); }
    .et-trio b { display: block; font-size: 24px; color: var(--et-ink); }
    .et-trio span { font-size: 12px; color: var(--et-muted); }
    .et-trio a:hover { background: var(--et-tint); }

    .et-week { display: grid; grid-template-columns: repeat(var(--et-days, 5), minmax(0, 1fr)); border: 1px solid var(--et-line); border-radius: var(--et-radius); overflow: hidden; background: var(--et-surface); }
    .et-weekday { min-height: 110px; border-left: 1px solid var(--et-rule); }
    .et-weekday:first-child { border-left: 0; }
    .et-weekday-name { padding: 9px 10px; font-size: 12px; font-weight: 700; text-transform: uppercase; letter-spacing: .08em; color: var(--et-muted); border-bottom: 1px solid var(--et-rule); background: var(--et-tint); }
    .et-weekday.is-today .et-weekday-name { background: var(--et-ink); color: #fff; }
    .et-weekday.is-today { background: #fbfcfd; }
    .et-slot { margin: 8px; padding: 7px 8px; border-radius: 8px; background: var(--et-tint); border-left: 3px solid var(--et-accent); font-size: 12px; line-height: 1.35; }
    .et-slot b { display: block; color: var(--et-ink); }
    .et-slot span { color: var(--et-muted); }
    .et-slot-none { margin: 10px; font-size: 12px; color: var(--et-faint); }
    @media (max-width: 991.98px) {
        .et-week { grid-template-columns: 1fr; }
        .et-weekday { min-height: 0; border-left: 0; border-top: 1px solid var(--et-rule); }
        .et-weekday:first-child { border-top: 0; }
        .et-weekday.is-empty { display: none; }
    }
    @media (max-width: 575.98px) {
        .et-period { grid-template-columns: 52px 18px 1fr; padding: 10px 14px; gap: 0 10px; }
        .et-todo a { grid-template-columns: 46px 1fr auto; padding: 11px 14px; }
        .et-panel-head, .et-list > li, .et-duty a, .et-duty-name { padding-left: 14px; padding-right: 14px; }
    }
    /* The desktop workspace (resources/css/app.css, 1024px and wider) draws
       screens like an installed program: flatter panels, and the greeting as a
       slim strip rather than a banner. Its rules restyle #welcome-card; these
       keep the day book's margin and ruling inside that strip. */
    @media (min-width: 1024px) {
        .et-dash { --et-radius: 6px; }
        .et-dash > * + * { margin-top: 18px; }
        html #welcome-card.et-mast {
            display: flex; align-items: center; gap: 0 22px; padding: 12px 18px;
            background-color: #fff;
            background-image:
                linear-gradient(to right, transparent 87px, var(--et-margin) 87px, var(--et-margin) 88px, transparent 88px),
                repeating-linear-gradient(to bottom, transparent 0, transparent 23px, var(--et-rule) 23px, var(--et-rule) 24px);
            border: 0; box-shadow: 0 0 0 1px #d6dbe1;
        }
        #welcome-card .et-date { width: 58px; }
        #welcome-card .et-date-day { font-size: 32px; }
        #welcome-card .et-date-week { margin-top: 3px; font-size: 10px; }
        #welcome-card .et-date-month { display: none; }
        #welcome-card .et-mast-main { flex: 1; padding-left: 0; }
        #welcome-card .et-eyebrow { margin-bottom: 2px; font-size: 10px; }
        #welcome-card .et-greet { font-size: 21px; }
        #welcome-card .et-lede { margin-top: 3px; font-size: 14px; }
        #welcome-card .et-mast-side { margin-left: auto; gap: 4px; }
        .et-panel, .et-figure, .et-trio, .et-week, .et-action { border: 0; box-shadow: 0 0 0 1px #d6dbe1; }
        a.et-figure:hover, .et-action:hover { box-shadow: 0 0 0 1px #9ccfc7; }
    }
    @media (prefers-reduced-motion: reduce) {
        .et-dash * { transition: none !important; }
    }
</style>
