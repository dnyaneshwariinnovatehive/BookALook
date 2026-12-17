"use client";
import { useState, useEffect, ReactNode } from "react";
import s from "./center.module.css";

const endpoint = "/api/superadmin/notice-center";
async function api(query = "", payload?: unknown) {
  const res = await fetch(
    endpoint + query,
    payload
      ? {
          method: "POST",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify(payload),
        }
      : { cache: "no-store" },
  );
  const data = await res.json();
  if (!res.ok) throw Error(data.message || "Request failed");
  return data;
}
const tabs = [
  "Overview",
  "Send notification",
  "Campaigns",
  "Audiences",
  "Automations",
  "Templates",
];
const roles: Record<string, string> = {
  customer: "Customers",
  admin: "Salon owners",
  service_provider: "Service providers",
  collaborator: "Collaborators",
};
const words = (x: string) =>
  x.replaceAll("_", " ").replace(/^./, (a) => a.toUpperCase());
type Rule = { field: string; op: string; value: string };
type Person = { id: string; name: string };
const blank = () => ({
  key: "",
  automatic: false,
  role: "customer",
  name: "",
  match: "all",
  rules: [] as Rule[],
  users: [] as string[],
  salons: [] as string[],
  days: 0,
  title: "",
  body: "",
  alternative: "",
  image: "",
  button: "View",
  push: true,
  destination: "inbox",
  target: "",
  offer: "",
  start: "",
  end: "",
  repeat: "once",
});
type Config = ReturnType<typeof blank>;
type RecordRow = {
  id: string;
  name: string;
  status: string;
  kind: string;
  config: Config;
  created_at: string;
  due_at: string;
  author_id: string;
  sends_count: number;
  reads: number;
  accepted: number;
  failed: number;
  opens: number;
  clicks: number;
};
type Data = {
  items: RecordRow[];
  fields: Record<string, string[]>;
  text: string[];
  dest: Record<string, string[]>;
  quiet: boolean;
  offers: Person[];
  unique: number;
  optouts: number;
};
const presets: [
  string,
  string,
  string,
  string,
  string,
  string,
  string,
  string,
  string,
][] = [
  [
    "New reward tier",
    "admin",
    "tier_unlocked",
    "eq",
    "1",
    "achieved",
    "You've reached a new reward tier",
    "Congratulations, {{salon_name}}! Open your wallet to see your new tier.",
    "wallet",
  ],
  [
    "Coins earned",
    "admin",
    "earned_today",
    "gte",
    "1",
    "day",
    "Your rewards today",
    "Your salon has earned {{earned_today}} coins so far today.",
    "wallet",
  ],
  [
    "Getting started",
    "customer",
    "registered_days",
    "eq",
    "3",
    "once",
    "Ready for your first booking?",
    "Find an available salon and book your next visit.",
    "explore",
  ],
  [
    "Profile checklist",
    "admin",
    "profile_incomplete",
    "eq",
    "1",
    "once",
    "Finish setting up {{salon_name}}",
    "Check your salon cover photo and service list.",
    "inbox",
  ],
  [
    "New feedback",
    "service_provider",
    "new_review_days",
    "eq",
    "0",
    "day",
    "New customer feedback",
    "A customer reviewed an appointment you served.",
    "inbox",
  ],
  [
    "Almost there",
    "admin",
    "remaining",
    "lte",
    "5",
    "tier",
    "Your next reward is close",
    "{{salon_name}} needs just {{remaining_bookings}} more completed online bookings to reach the next tier.",
    "wallet",
  ],
  [
    "Renewal reminder",
    "admin",
    "plan_days",
    "eq",
    "3",
    "plan",
    "Plan expiring soon",
    "Your plan for {{salon_name}} expires on {{subscription_expiry}}.",
    "subscription",
  ],
  [
    "Unused coins",
    "admin",
    "coins",
    "gte",
    "100",
    "once",
    "Your rewards are waiting",
    "You have {{reward_points}} coins. Check your wallet for redemption options.",
    "wallet",
  ],
  [
    "First visit",
    "customer",
    "visits",
    "eq",
    "1",
    "once",
    "Thanks for your first visit",
    "How did it go, {{first_name}}? Share a review in your bookings.",
    "bookings",
  ],
  [
    "Return visit",
    "customer",
    "last_visit_days",
    "gte",
    "30",
    "visit",
    "Ready for your next visit?",
    "Explore salons and find an appointment that works for you.",
    "explore",
  ],
  [
    "Cart reminder",
    "customer",
    "cart_hours",
    "gte",
    "2",
    "cart",
    "Still deciding?",
    "Review your cart and choose a time that suits you.",
    "cart",
  ],
  [
    "Birthday greeting",
    "customer",
    "birthday_days",
    "eq",
    "0",
    "year",
    "Happy birthday, {{first_name}}!",
    "Treat yourself to a salon visit this week.",
    "explore",
  ],
  [
    "Daily schedule",
    "service_provider",
    "today",
    "gte",
    "1",
    "day",
    "Your schedule today",
    "You have {{today}} scheduled appointments today.",
    "inbox",
  ],
  [
    "Draft follow-up",
    "collaborator",
    "drafts",
    "gte",
    "1",
    "once",
    "Salon draft pending",
    "Check your pending salon drafts and finish onboarding.",
    "inbox",
  ],
];
function Picker({
  scope,
  role,
  ids,
  change,
  single = false,
}: {
  scope: string;
  role: string;
  ids: string[];
  change: (ids: string[]) => void;
  single?: boolean;
}) {
  const [term, set] = useState(""),
    [results, list] = useState<Person[]>([]),
    [labels, label] = useState<Record<string, string>>({});
  useEffect(() => {
    let live = true;
    const timer = setTimeout(() => {
      if (term.trim().length >= 2)
        api("?" + new URLSearchParams({ search: term, scope, role }))
          .then((r) => {
            if (live) list(r);
          })
          .catch(() => list([]));
    }, 300);
    return () => {
      live = false;
      clearTimeout(timer);
    };
  }, [term, role, scope]);
  return (
    <div>
      <input
        aria-label={"Search " + scope}
        placeholder={"Search " + scope + " by name or phone"}
        value={term}
        onChange={(e) => {
          set(e.target.value);
          list([]);
        }}
      />
      {results.map((r) => (
        <button
          key={r.id}
          onClick={() => {
            change(single ? [r.id] : Array.from(new Set([...ids, r.id])));
            label({ ...labels, [r.id]: r.name });
            set("");
            list([]);
          }}
        >
          {r.name} +
        </button>
      ))}
      {ids.map((id) => (
        <button key={id} onClick={() => change(ids.filter((i) => i !== id))}>
          {labels[id] || id.slice(0, 8)} ×
        </button>
      ))}
    </div>
  );
}
const stamp = (x: string) =>
  x
    ? new Date(x).toLocaleString("en-IN", {
        dateStyle: "medium",
        timeStyle: "short",
      })
    : "—";
export default function NoticeCenter({ children }: { children: ReactNode }) {
  const [tab, T] = useState(0),
    [data, D] = useState<Data>(),
    [f, F] = useState(blank),
    [step, S] = useState(0),
    [auto, A] = useState(false),
    [busy, B] = useState(false),
    [error, E] = useState(""),
    [note, N] = useState(""),
    [query, Q] = useState(""),
    [tests, X] = useState<string[]>([]),
    [counts, C] = useState<{
      matched: number;
      eligible: number;
      push: number;
    }>(),
    [report, R] = useState<{
      job: RecordRow;
      count: number;
      revenue: number;
      redeemed: number;
      variants: {
        variant: string;
        sent: number;
        opens: number;
        clicks: number;
      }[];
    }>();
  async function task(fn: () => Promise<void>) {
    B(true);
    E("");
    N("");
    try {
      await fn();
    } catch (e) {
      E(String(e));
    } finally {
      B(false);
    }
  }
  useEffect(() => {
    api()
      .then(D)
      .catch((e) => E(String(e)));
  }, []);
  function update(p: Partial<Config>) {
    F({ ...f, ...p });
    C(undefined);
  }
  function go(i: number) {
    T(i);
    E("");
    N("");
    R(undefined);
    Q("");
  }
  function start(p: Partial<Config> = {}, automatic = false) {
    F({
      ...blank(),
      ...Object.fromEntries(Object.entries(p).filter(([, v]) => v != null)),
      key: crypto.randomUUID(),
    });
    S(0);
    A(automatic);
    X([]);
    C(undefined);
    go(1);
  }
  const items = data?.items || [];
  const saved = items.filter((i) => i.status === "saved");
  const campaigns = items.filter((i) => i.kind !== "audience");
  const sum = (
    k: "sends_count" | "opens" | "clicks" | "failed" | "accepted" | "reads",
  ) => campaigns.reduce((a, b) => a + Number(b[k]), 0);
  const list = (
    tab === 3
      ? saved
      : tab === 4
        ? campaigns.filter((i) => i.kind === "automation")
        : tab === 0
          ? campaigns.slice(0, 5)
          : campaigns.filter((i) => i.kind !== "automation")
  ).filter((i) => i.name.toLowerCase().includes(query.toLowerCase()));
  const submit = (action: string, id?: string) =>
    task(async () => {
      if (
        action === "test" &&
        !confirm(
          "Send a real test notification to " +
            tests.length +
            " selected accounts?",
        )
      )
        return;
      if (
        ["cancel", "pause", "resume"].includes(action) &&
        !confirm(words(action) + " this item?")
      )
        return;
      const result = await api(
        "",
        id
          ? { action, id }
          : {
              ...f,
              automatic: auto,
              start: f.start ? new Date(f.start).toISOString() : "",
              end: f.end ? new Date(f.end).toISOString() : "",
              action,
              key:
                action === "preview" ||
                action === "schedule" ||
                action === "automation"
                  ? f.key
                  : crypto.randomUUID(),
              ...(action === "test"
                ? { users: tests, rules: [], salons: [], repeat: "once" }
                : {}),
            },
      );
      if (action === "preview") {
        C(result);
        S(3);
        return;
      }
      if (
        action === "schedule" ||
        action === "automation" ||
        action === "draft"
      ) {
        go(action === "automation" ? 4 : 2);
        F(blank());
        S(0);
      }
      N(
        action === "test"
          ? "Test scheduled for the selected accounts."
          : action === "audience"
            ? "Audience saved."
            : "Saved · " + (result.status || "updated"),
      );
      D(await api());
    });
  const fields = data?.fields[f.role] || [];
  const tokens = [
    "first_name",
    "city",
    "visits",
    "today",
    ...(f.role === "collaborator" ? [] : ["salon_name"]),
    ...(f.role === "admin"
      ? [
          "remaining_bookings",
          "earned_today",
          "reward_points",
          "next_reward",
          "subscription_expiry",
        ]
      : []),
    ...(f.offer ? ["offer_name", "discount_percentage"] : []),
  ];
  const samples: Record<string, string> = {
    first_name: "Aditi",
    city: "Pune",
    visits: "12",
    today: "4",
    salon_name: "Glow Studio",
    remaining_bookings: "5",
    next_reward: "100",
    earned_today: "20",
    reward_points: "75",
    subscription_expiry: "28 Dec",
    offer_name: data?.offers.find((x) => x.id === f.offer)?.name || "Welcome",
    discount_percentage: "20",
  };
  const render = (str: string) =>
    str.replace(/\{\{(\w+)\}\}/g, (_, token) => samples[token] || "—");
  const editRule = (i: number, p: Partial<Rule>) =>
    update({ rules: f.rules.map((r, j) => (j === i ? { ...r, ...p } : r)) });
  return (
    <main className={s.center}>
      <header>
        <div>
          <small>BOOKALOOK / COMMUNICATIONS</small>
          <h1>Notifications</h1>
        </div>
        <button className={s.primary} onClick={() => start()}>
          ＋ Create notification
        </button>
      </header>
      <nav>
        {tabs.map((t, i) => (
          <button
            key={t}
            aria-current={tab === i}
            onClick={() => (i === 1 && !f.key ? start() : go(i))}
          >
            {t}
          </button>
        ))}
      </nav>
      {error && (
        <p role="alert">
          {error}{" "}
          <button onClick={() => task(async () => D(await api()))}>
            Retry
          </button>
        </p>
      )}
      {note && <p role="status">{note}</p>}
      {tab === 5 ? (
        children
      ) : !data ? (
        <p>Loading campaigns…</p>
      ) : (
        <fieldset disabled={busy}>
          {tab === 0 && (
            <>
              <div className={s.metrics}>
                {[
                  ["Inbox sends", sum("sends_count")],
                  ["Push accepted", sum("accepted")],
                  ["Unique accounts", data.unique],
                  ["Opened", sum("opens")],
                  ["Clicks", sum("clicks")],
                  ["Push failures", sum("failed")],
                  ["Opted out", data.optouts],
                ].map(([k, v]) => (
                  <section key={k}>
                    <small>{k}</small>
                    <strong>{v}</strong>
                  </section>
                ))}
              </div>
              <section className={s.hero}>
                <div>
                  <small>PARTNER REWARDS</small>
                  <h2>Help salons reach their next tier</h2>
                  <p>Remind owners when only a few eligible bookings remain.</p>
                </div>
                <button onClick={() => go(4)}>Explore automations →</button>
              </section>
            </>
          )}
          {tab === 4 && (
            <>
              <h2>Start with a rule</h2>
              <div className={s.grid}>
                {presets.map(
                  ([
                    name,
                    role,
                    field,
                    op,
                    value,
                    repeat,
                    title,
                    body,
                    destination,
                  ]) => (
                    <button
                      key={name}
                      onClick={() =>
                        start(
                          {
                            name,
                            role,
                            rules: [
                              { field, op, value },
                              ...(field === "registered_days"
                                ? [
                                    { field: "visits", op: "eq", value: "0" },
                                    { field: "upcoming", op: "eq", value: "0" },
                                  ]
                                : field === "last_visit_days"
                                  ? [
                                      {
                                        field: "upcoming",
                                        op: "eq",
                                        value: "0",
                                      },
                                    ]
                                  : []),
                            ],
                            repeat,
                            title,
                            body,
                            destination,
                          },
                          true,
                        )
                      }
                    >
                      <small>{roles[role]}</small>
                      <h3>{name} ↗</h3>
                      {body}
                    </button>
                  ),
                )}
              </div>
            </>
          )}
          {tab !== 1 ? (
            <section>
              <header>
                <h2>{tab === 0 ? "Recent campaigns" : tabs[tab]}</h2>
                <input
                  placeholder="Find by name"
                  value={query}
                  onChange={(e) => Q(e.target.value)}
                />
                <button onClick={() => task(async () => D(await api()))}>
                  Refresh
                </button>
              </header>
              {list.length === 0 && (
                <p>
                  {tab === 3
                    ? "Create a notification and save its filters to reuse an audience."
                    : "No matching campaigns yet."}
                </p>
              )}
              {list.map((item) => (
                <div className={s.line} key={item.id}>
                  <div>
                    <b>{item.name}</b>
                    <p>
                      {roles[item.config.role]} · {item.config.rules.length}{" "}
                      rules ·{" "}
                      {stamp(
                        item.status === "scheduled"
                          ? item.due_at
                          : item.created_at,
                      )}
                    </p>
                  </div>
                  <span>{words(item.status)}</span>
                  {tab !== 3 && (
                    <button
                      onClick={() =>
                        task(async () =>
                          R({
                            job: item,
                            ...(await api("?report=" + item.id)),
                          }),
                        )
                      }
                    >
                      {item.sends_count} sends · Report
                    </button>
                  )}
                  <button
                    onClick={() =>
                      start(
                        tab === 3
                          ? {
                              role: item.config.role,
                              match: item.config.match,
                              days: item.config.days,
                              rules: item.config.rules,
                              users: item.config.users,
                              salons: item.config.salons,
                            }
                          : { ...item.config, start: "", end: "" },
                        item.kind === "automation" || item.config.automatic,
                      )
                    }
                  >
                    {tab === 3
                      ? "Use audience"
                      : item.status === "draft"
                        ? "Continue"
                        : "Duplicate"}
                  </button>
                  {["paused", "active"].includes(item.status) && (
                    <button
                      onClick={() =>
                        submit(
                          item.status === "active" ? "pause" : "resume",
                          item.id,
                        )
                      }
                    >
                      {item.status === "active" ? "Pause" : "Resume"}
                    </button>
                  )}
                  {["scheduled", "saved", "draft", "paused", "failed"].includes(
                    item.status,
                  ) && (
                    <button onClick={() => submit("cancel", item.id)}>
                      {tab === 3 ? "Archive" : "Cancel"}
                    </button>
                  )}
                </div>
              ))}
              {report && (
                <dialog open>
                  <button onClick={() => R(undefined)}>Close ×</button>
                  <h2>{report.job.name}</h2>
                  <b>{report.job.config.title}</b>
                  <p>{report.job.config.body}</p>
                  {report.job.config.alternative && (
                    <>
                      <b>Alternative message</b>
                      <p>{report.job.config.alternative}</p>
                      {report.variants.map((v) => (
                        <p key={v.variant}>
                          {v.variant} · {v.sent} sent · {v.opens} opens ·{" "}
                          {v.clicks} clicks
                        </p>
                      ))}
                    </>
                  )}
                  <p>
                    {report.job.sends_count} inbox sends · {report.job.reads}{" "}
                    read · {report.job.accepted} accepted by push provider ·{" "}
                    {report.job.failed} with failures
                  </p>
                  <p>
                    {report.job.opens} opens · {report.job.clicks} clicks ·{" "}
                    {(
                      (report.job.clicks * 100) /
                      Math.max(1, report.job.sends_count)
                    ).toFixed(1)}
                    % click rate
                  </p>
                  <h3>
                    {report.count} completed bookings · ₹
                    {report.revenue.toLocaleString("en-IN")} billed ·{" "}
                    {report.redeemed} discounted
                  </h3>
                  <p>
                    Estimated by last click in the seven days before booking.
                    Read and push counts reflect retained notifications.
                  </p>
                  <small>
                    Created {stamp(report.job.created_at)} by{" "}
                    {report.job.author_id}
                  </small>
                </dialog>
              )}
            </section>
          ) : (
            <div className={s.compose}>
              <section>
                <div className={s.steps}>
                  {["Recipients", "Filters", "Message", "Review"].map(
                    (x, i) => (
                      <button
                        key={x}
                        aria-current={i === step}
                        disabled={i > step}
                        onClick={() => S(i)}
                      >
                        {i + 1} {x}
                      </button>
                    ),
                  )}
                </div>
                {step === 0 && (
                  <>
                    <h2>Who should hear from you?</h2>
                    <label>
                      Internal campaign name
                      <input
                        value={f.name}
                        onChange={(e) => update({ name: e.target.value })}
                        placeholder="Pune weekend offer"
                        maxLength={100}
                      />
                    </label>
                    <label>
                      Recipient group
                      <select
                        value={f.role}
                        onChange={(e) => {
                          X([]);
                          update({
                            ...blank(),
                            key: f.key,
                            name: f.name,
                            role: e.target.value,
                          });
                        }}
                      >
                        {Object.entries(roles).map(([r, label]) => (
                          <option key={r} value={r}>
                            {label}
                          </option>
                        ))}
                      </select>
                    </label>
                    <label>
                      Specific accounts · leave empty for all in this group
                    </label>
                    <Picker
                      scope="users"
                      ids={f.users}
                      role={f.role}
                      change={(users) => update({ users })}
                    />
                    {f.role !== "collaborator" && (
                      <>
                        <label>
                          {f.role === "customer"
                            ? "Completed visits at"
                            : "Limit to salons"}{" "}
                          · optional
                        </label>
                        <Picker
                          scope="salons"
                          role={f.role}
                          ids={f.salons}
                          change={(salons) => update({ salons })}
                        />
                      </>
                    )}
                    <label>
                      Delivery mode
                      <select
                        value={auto ? "auto" : "manual"}
                        onChange={(e) => {
                          A(e.target.value === "auto");
                          update({ repeat: "once" });
                        }}
                      >
                        <option value="manual">One-time campaign</option>
                        <option value="auto">
                          Automatic when filters match
                        </option>
                      </select>
                    </label>
                  </>
                )}
                {step === 1 && (
                  <>
                    <h2>Audience conditions</h2>
                    <p>
                      City uses the saved profile or workplace. Visit and spend
                      totals include completed appointments. Last visit uses
                      full history.
                    </p>
                    <div className={s.row}>
                      <label>
                        Match
                        <select
                          value={f.match}
                          onChange={(e) => update({ match: e.target.value })}
                        >
                          <option value="all">All rules (AND)</option>
                          <option value="any">Any rule (OR)</option>
                        </select>
                      </label>
                      <label>
                        Activity window
                        <select
                          value={f.days}
                          onChange={(e) =>
                            update({ days: Number(e.target.value) })
                          }
                        >
                          {[0, 7, 14, 30, 60, 90, 180, 365].map((d) => (
                            <option key={d} value={d}>
                              {d ? d + " days" : "Lifetime"}
                            </option>
                          ))}
                        </select>
                      </label>
                    </div>
                    {f.rules.map((rule, i) => (
                      <div className={s.row} key={i}>
                        <select
                          aria-label="Attribute"
                          value={rule.field}
                          onChange={(e) =>
                            editRule(i, {
                              field: e.target.value,
                              op: "eq",
                              value: "",
                            })
                          }
                        >
                          {fields.map((field) => (
                            <option key={field} value={field}>
                              {words(field)}
                            </option>
                          ))}
                        </select>
                        <select
                          aria-label="Comparison"
                          value={rule.op}
                          onChange={(e) => editRule(i, { op: e.target.value })}
                        >
                          <option value="eq">Equals</option>
                          {data.text.includes(rule.field) ? (
                            <option value="contains">Contains</option>
                          ) : (
                            <>
                              <option value="gte">At least</option>
                              <option value="lte">At most</option>
                            </>
                          )}
                        </select>
                        <input
                          placeholder={
                            data.text.includes(rule.field) ? "Text" : "Number"
                          }
                          aria-label="Value"
                          value={rule.value}
                          onChange={(e) =>
                            editRule(i, { value: e.target.value })
                          }
                        />
                        <button
                          aria-label="Remove filter"
                          onClick={() =>
                            update({ rules: f.rules.filter((_, j) => i !== j) })
                          }
                        >
                          ×
                        </button>
                      </div>
                    ))}
                    <button
                      onClick={() =>
                        update({
                          rules: [
                            ...f.rules,
                            { field: "city", op: "eq", value: "" },
                          ],
                        })
                      }
                    >
                      ＋ Add filter
                    </button>
                    <button
                      disabled={!f.name.trim()}
                      onClick={() => submit("audience")}
                    >
                      Save audience
                    </button>
                    <p>
                      Use 1 for yes and 0 for no. Remaining counts completed
                      online bookings needed for the next tier. Negative plan
                      days mean expired.
                    </p>
                    {auto && (
                      <label>
                        Repeat while eligible
                        <select
                          value={f.repeat}
                          onChange={(e) => update({ repeat: e.target.value })}
                        >
                          {Object.entries({
                            once: "Once per account",
                            day: "Once per day",
                            year: "Once per calendar year",
                            ...(f.role !== "collaborator"
                              ? { visit: "Once per completed visit" }
                              : {}),
                            ...(f.role === "admin"
                              ? {
                                  tier: "Once per salon and next tier",
                                  achieved: "Once per tier reached",
                                  plan: "Once per plan expiry",
                                }
                              : {}),
                            ...(f.role === "customer"
                              ? { cart: "Once per cart update" }
                              : {}),
                          }).map(([k, v]) => (
                            <option key={k} value={k}>
                              {v}
                            </option>
                          ))}
                        </select>
                      </label>
                    )}
                  </>
                )}
                {step === 2 && (
                  <>
                    <h2>Compose your notification</h2>
                    <label>
                      Title
                      <input
                        maxLength={110}
                        value={f.title}
                        onChange={(e) => update({ title: e.target.value })}
                      />
                    </label>
                    <label>
                      Message
                      <textarea
                        rows={4}
                        value={f.body}
                        maxLength={350}
                        onChange={(e) => update({ body: e.target.value })}
                      />
                    </label>
                    <details open={!!f.alternative || undefined}>
                      <summary>A/B test · optional</summary>
                      <label>
                        Alternative message
                        <textarea
                          rows={3}
                          value={f.alternative}
                          maxLength={350}
                          onChange={(e) =>
                            update({ alternative: e.target.value })
                          }
                        />
                      </label>
                      <p>
                        Split accounts roughly equally between two messages.
                        Each account stays in the same group. Compare results in
                        the report.
                      </p>
                    </details>
                    {tokens.map((t) => (
                      <button
                        key={t}
                        className={s.pill}
                        onClick={() =>
                          update({ body: f.body + "{{" + t + "}}" })
                        }
                      >
                        {words(t)}
                      </button>
                    ))}
                    <p>Recipients missing a required value are skipped.</p>
                    <label>
                      Linked offer · optional
                      <select
                        value={f.offer}
                        onChange={(e) =>
                          update({
                            offer: e.target.value,
                            ...(e.target.value && f.role === "customer"
                              ? { destination: "salon" }
                              : {}),
                          })
                        }
                      >
                        <option value="">None</option>
                        {data.offers.map((o) => (
                          <option key={o.id} value={o.id}>
                            {o.name}
                          </option>
                        ))}
                      </select>
                    </label>
                    <label>
                      Push banner · up to 2 MB
                      <input
                        type="file"
                        accept="image/png,image/jpeg,image/webp"
                        onChange={(e) => {
                          const file = e.target.files?.[0];
                          if (file)
                            task(async () => {
                              const form = new FormData();
                              form.append("image", file);
                              const r = await fetch(
                                "/api/superadmin/notification-templates/upload-image",
                                { method: "POST", body: form },
                              );
                              if (!r.ok) throw Error("Could not upload image");
                              update({ image: (await r.json()).url });
                            });
                        }}
                      />
                    </label>
                    {f.image && (
                      <button onClick={() => update({ image: "" })}>
                        Remove banner
                      </button>
                    )}
                    <div className={s.row}>
                      <label>
                        Tap destination
                        <select
                          value={f.destination}
                          disabled={!!f.offer && f.role === "customer"}
                          onChange={(e) =>
                            update({ destination: e.target.value, target: "" })
                          }
                        >
                          {data.dest[f.role].map((d) => (
                            <option key={d} value={d}>
                              {d === "refunds" && f.role === "customer"
                                ? "Refunds via My bookings"
                                : d === "offers"
                                  ? "Explore offers"
                                  : words(d)}
                            </option>
                          ))}
                        </select>
                      </label>
                      <label>
                        Button label
                        <input
                          maxLength={32}
                          value={f.button}
                          onChange={(e) => update({ button: e.target.value })}
                        />
                      </label>
                    </div>
                    {f.offer && f.role === "customer" && (
                      <p>
                        Choose a participating salon. Only customers who qualify
                        for the linked offer at that salon are eligible.
                      </p>
                    )}
                    {f.destination === "salon" && (
                      <Picker
                        single
                        scope="salons"
                        role={f.role}
                        ids={f.target ? [f.target] : []}
                        change={(ids) => update({ target: ids[0] || "" })}
                      />
                    )}
                    <label>
                      <input
                        type="checkbox"
                        checked={f.push}
                        onChange={(e) => update({ push: e.target.checked })}
                      />{" "}
                      Send a push alongside the inbox message
                    </label>
                    <div className={s.row}>
                      {(["start", "end"] as const).map((k) => (
                        <label key={k}>
                          {k === "start"
                            ? "Start · blank for next run"
                            : "Expiry · optional"}{" "}
                          (local)
                          <input
                            type="datetime-local"
                            value={f[k]}
                            onChange={(e) => update({ [k]: e.target.value })}
                          />
                        </label>
                      ))}
                    </div>
                    <details>
                      <summary>Test with selected accounts</summary>
                      <p>
                        This sends a real message to up to five people in this
                        role, ignoring audience filters. Quiet hours and
                        preferences apply.
                      </p>
                      <Picker
                        scope="users"
                        role={f.role}
                        ids={tests}
                        change={X}
                      />
                      <button
                        disabled={!tests.length}
                        onClick={() => submit("test")}
                      >
                        Send test
                      </button>
                    </details>
                  </>
                )}
                {step === 3 && counts && (
                  <>
                    <h2>Review {f.name}</h2>
                    <p>
                      {f.push ? "Push and inbox" : "Inbox only"} ·{" "}
                      {words(f.destination)} {f.alternative ? "· A/B test" : ""}
                    </p>
                    <h3>
                      {roles[f.role]} · {f.match} filters
                    </h3>
                    <p>
                      {f.users.length || "All"} accounts ·{" "}
                      {f.salons.length || "All"} salons ·{" "}
                      {f.days ? f.days + " days" : "Lifetime"}
                    </p>
                    {f.rules.map((r, i) => (
                      <p key={i}>
                        {words(r.field)} {r.op} {r.value}
                      </p>
                    ))}
                    <div className={s.metrics}>
                      {Object.entries(counts).map(([k, v]) => (
                        <section key={k}>
                          <small>{words(k)}</small>
                          <strong>{v}</strong>
                        </section>
                      ))}
                    </div>
                    <p>
                      Estimated before daily caps, repeat checks and missing
                      personalisation. Eligibility is rechecked at delivery.
                    </p>
                    <p>
                      {auto ? "Automation · " + words(f.repeat) : "One-time"} ·{" "}
                      {f.start ? stamp(f.start) : "Next available run"} ·{" "}
                      {f.end ? "Expires " + stamp(f.end) : "No expiry"}
                    </p>
                    <button
                      className={s.primary}
                      disabled={!auto && !counts.eligible}
                      onClick={() => submit(auto ? "automation" : "schedule")}
                    >
                      {auto
                        ? "Activate automation"
                        : f.start || data.quiet
                          ? "Schedule campaign"
                          : "Confirm and send"}
                    </button>
                  </>
                )}
                <footer>
                  {step > 0 && (
                    <button onClick={() => S(step - 1)}>Back</button>
                  )}
                  <button
                    disabled={!f.name.trim()}
                    onClick={() => submit("draft")}
                  >
                    Save draft
                  </button>
                  {step < 3 && (
                    <button
                      className={s.primary}
                      disabled={
                        !f.name.trim() ||
                        (step === 2 && (!f.title.trim() || !f.body.trim())) ||
                        (step === 1 && auto && !f.rules.length)
                      }
                      onClick={() =>
                        step === 2 ? submit("preview") : S(step + 1)
                      }
                    >
                      {busy
                        ? "Working…"
                        : step === 2
                          ? "Preview audience"
                          : "Continue →"}
                    </button>
                  )}
                </footer>
              </section>
              <aside>
                <section className={s.preview}>
                  <small>EXAMPLE PREVIEW</small>
                  <article>
                    <small>
                      BookALook {f.role === "customer" ? "" : "Partner"} · now
                    </small>
                    <h3>{render(f.title) || "Notification title"}</h3>
                    {render(f.body) || "Your message will appear here."}
                    {f.alternative && (
                      <>
                        <hr />
                        <small>VARIANT B</small>
                        <p>{render(f.alternative)}</p>
                      </>
                    )}
                    {f.image && (
                      <div
                        className={s.banner}
                        style={{
                          backgroundImage:
                            "url(" + JSON.stringify(f.image) + ")",
                        }}
                      />
                    )}
                    <p>
                      {f.button} → {words(f.destination)}
                    </p>
                  </article>
                </section>
                <section>
                  <b>Delivery safeguards</b>
                  <p>
                    Offers respect notification preferences. Campaigns wait
                    between 10 PM and 9 AM IST. The default limit is two per
                    person per day.
                  </p>
                </section>
              </aside>
            </div>
          )}
        </fieldset>
      )}
    </main>
  );
}
