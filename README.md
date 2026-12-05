<p align="center"><img src="public/gml-logo.png" width="190" alt="Grid Modernization Laboratory"></p>

# iGrid · Kathmandu University

**A campus distribution grid, seen through seven three-phase meters.** iGrid connects the main transformer and six building meters to a research dashboard from the Grid Modernization Laboratory (GML), Kathmandu University, Dhulikhel. A researcher can follow a change in transformer demand, compare it with individual building loads, and inspect the readings behind the map.

**[Open the live dashboard ↗](https://gmlab.ku.edu.np/iGrid/)** · [Transformer thermal](https://gmlab.ku.edu.np/iGrid/#/thermal) · [Energy analytics](https://gmlab.ku.edu.np/iGrid/#/energy) · [Campus map](https://gmlab.ku.edu.np/iGrid/#/map) · [People](https://gmlab.ku.edu.np/iGrid/#/people)

**Project period** May 2025–April 2026 · **Status** Completed · **Funding** RDI, Kathmandu University

## Deployment v1.0

| Platform | Package | Contents |
| --- | --- | --- |
| cPanel | [Download ZIP](iGrid-cPanel.zip?raw=true) | Built dashboard, Apache routing, private PHP API and runtime libraries |
| VPS through Guacamole | [Download ZIP](iGrid-VPS-Guacamole.zip?raw=true) | MQTT worker, systemd user units, nginx dashboard and installer |

Each ZIP contains the full developer project in `developer/`, synthetic configuration examples and the operations manual. Production identities, relay keys and telemetry databases are provisioned privately. 

## Research objectives

- Preserve timestamped three-phase observations so a researcher can revisit a load change after it happens.
- Make the transformer sensitivity calculation traceable from phase measurements through its regression inputs to the displayed index.
- Compare building demand and energy across comparable periods, with missing intervals and measurement coverage visible.
- Locate observations on the campus study network and distinguish measured building demand from estimated demand on a branch.

## Methodology and system architecture

A meter measures its electrical connection. The collector subscribes to its MQTT stream, validates the message and associates the observation with the meter registry. SQLite preserves accepted readings and their timestamps. The dashboard requests public building aliases over HTTPS and uses the same underlying readings for all three research views.

```mermaid
flowchart LR
  subgraph Field["Campus measurement"]
    T["Main transformer"] --> M["Three-phase meters"]
    B["Six buildings"] --> M
  end
  M -->|MQTT| Q["Broker"]
  subgraph Service["PHP telemetry service"]
    Q --> C["CLI collector"]
    C --> V["Validate and timestamp"]
    V --> D[("SQLite history")]
    D --> A["PHP query API"]
  end
  A -->|HTTPS / JSON| S["React state"]
  S --> TH["Transformer thermal"]
  S --> EN["Building energy"]
  S --> MP["Campus map"]
  classDef field fill:#dcebdc,stroke:#56846d,color:#173c30
  classDef app fill:#d9ebf5,stroke:#437996,color:#153749
  class M,T,B field
  class C,V,A,S,TH,EN,MP app
```

**Collection workflow.** The PHP CLI worker runs independently of browser sessions. With local collection, it writes to the private database through PDO. When the worker runs on another machine, its delivery queue retains pending batches and sends them to the PHP receiver over authenticated HTTPS. The receiver commits the batch before acknowledging it. Broker connection state, individual meter freshness and historical coverage are separate signals.

## How the three workspaces work

| Workspace | Input → model → result | What the display means |
| --- | --- | --- |
| ⚡ **Transformer thermal** | Main-transformer phase currents and voltages → mean squared current, current imbalance and average voltage deviation → regression response → normalized thermal sensitivity index | The index describes modeled thermal response. Its bands and out-of-range indicators help interpret an operating point. Simulation lets the reader vary inputs independently of the live meter. The output has no temperature unit. |
| 📈 **Energy analytics** | Selected building → phase readings and measured power → demand, imbalance and loading indicators → time-window queries for energy and daily patterns | Historical comparisons use stored observations and Nepal-local time. The experimental forecast uses a recent reading and historical coverage of all 24 local hours to produce 15-minute estimates for the next hour or the next 24 hours. |
| 🗺️ **Campus grid map** | Public meter alias → bus on the study network → latest meter state → sum of reporting downstream building loads | Leaflet draws meter locations and network branches. An arrow estimates downstream demand. Missing telemetry leaves the physical condition of that line unknown. |

<p align="center"><img src="public/models/transformer-exterior.png" width="590" alt="Illustrative exterior model of the transformer used in the dashboard"></p>
<p align="center"><em>The transformer workspace uses this illustrative asset alongside the meter readings and thermal model.</em></p>

### From a reading to a research result

```mermaid
flowchart TD
  R["Stored or latest phase reading"]
  R --> I["Transformer currents and voltages"]
  I --> F["Current squared, imbalance, voltage deviation"]
  F --> H["Regression response and sensitivity band"]
  R --> P["Building power and time"]
  P --> E["Demand trend and energy over observed intervals"]
  P --> G["Meter-to-bus lookup"]
  G --> L["Downstream demand estimate on study branches"]
```

## Technical guide

| Layer | Language and location | Connection and responsibility |
| --- | --- | --- |
| Dashboard shell | React, TypeScript/TSX and CSS in [src/App.tsx](src/App.tsx), [src/components](src/components) and [src/workspace.css](src/workspace.css) | Hash routes select pages beneath `/iGrid/`. Vite compiles them into static HTML, JavaScript and CSS. |
| Browser data access | TypeScript in [telemetry.ts](src/lib/telemetry.ts), [store.ts](src/lib/store.ts), [history.ts](src/lib/history.ts) and [useLive.ts](src/lib/useLive.ts) | Polls the same-origin PHP status API, checks freshness, maintains selected-meter state and requests history for the active time window. |
| Thermal | [pages/thermal](src/pages/thermal) and [models/thermal.ts](src/lib/models/thermal.ts) | Reads the main-transformer snapshot and history. The browser evaluates the regression and renders its inputs, simulation and trend. |
| Energy | [pages/energy](src/pages/energy) and [models/energy.ts](src/lib/models/energy.ts) | Combines selected-meter state with history, analytics and forecast queries. ECharts renders the charts. |
| Map | [pages/map](src/pages/map) and [grid.ts](src/lib/grid.ts) | Combines current status with the study topology in the browser. Network overlays and basemap imagery are separate layers. |
| Collector and delivery | PHP CLI in [collector.php](deploy/php/collector.php) and [delivery.php](deploy/php/delivery.php) | Composer supplies the MQTT client. Validated messages follow the local storage or queued relay path. |
| HTTP service | PHP in [public/api.php](deploy/php/public/api.php), [api.php](deploy/php/api.php), [queries.php](deploy/php/queries.php) and [ingest.php](deploy/php/ingest.php) | The public entry point dispatches reads to query functions. The authenticated relay uses a separate ingestion path. Responses identify meters by public aliases. |
| Persistence | SQL through PHP PDO in [storage.php](deploy/php/storage.php) | Creates and opens a private runtime file, `gml-private/gml.sqlite`. Tables hold readings, events, collector state and saved predictions. The repository includes the schema code and a fictional meter registry. |

## Build, run and verify

Use Node.js 22.12+ and npm for the frontend, and PHP 8.2+ in the 8.x series with PDO SQLite, SQLite JSON support and Composer for the service.

```sh
npm ci
npm test
npm run build
composer --working-dir=deploy/php install --no-dev --prefer-dist
php deploy/php/tests/telemetry.php
```

For a local UI session, run `npm run dev` and select **Demo dataset** in the dashboard. To collect real measurements, the operator provisions the meter registry and collector settings privately. The example files in [deploy/php](deploy/php) describe the formats.

**Web deployment.** Serve the contents of `dist/` and both files from `deploy/php/public/` (including `.htaccess`) at `/iGrid/` with HTTPS and Apache-compatible rewrites. Place the PHP service files and their Composer `vendor/` directory in `gml-php/` beside the document root. The sibling `gml-private/` directory holds the operator-supplied `meters.json`, `collector.php` settings and writable SQLite file. Supervise the CLI worker at `gml-php/collector.php`. The browser needs only the public site URL.

## Results and interpretation

- Release verification exercised seven simulated MQTT streams end to end. Readings reached storage, appeared under the expected building aliases, and remained queryable after the collector stopped.
- The relay test interrupted delivery and verified that queued readings arrived after restart. The database tests also exercised migration, replay handling and rollback.
- Browser and route tests covered the research views with live, demo and absent data. The dashboard exposes the age and availability of observations so a gap can be distinguished from a measured zero.

These are software verification results. Field accuracy for thermal response, feeder estimates and forecasts requires independent reference measurements.

## People

| Contributor | Project role |
| --- | --- |
| Dr. Samundra Gurung | Lab Lead · Assistant Professor, Kathmandu University |
| [Saujan Prakash Niroula](https://github.com/sauzanniraula) | System design and implementation · Research Assistant Intern · Undergraduate EEE, Kathmandu University |
| Shirish Khadka | Research Assistant Intern · Undergraduate EEE, Kathmandu University |
| Sakchhyam Sharma | Research Assistant Intern · Undergraduate EEE, Kathmandu University |
| Ronen Scharya | Research Assistant Intern · Undergraduate EEE, Kathmandu University |
| Shubham Bhandari | Research Assistant Intern · Undergraduate EEE, Kathmandu University |

## Future work and conclusion

Field-check the meter-to-bus assignments, compare modeled thermal response against independent temperature measurements, and evaluate forecast error over held-out periods and seasons. Each step tests a different source of uncertainty in the dashboard.

iGrid provides a common measurement record for three questions about the campus grid: how the main transformer responds to loading, when buildings draw energy, and where that demand appears on the study network. The strongest next result would be a quantified comparison between those estimates and independent field observations.

## Copyright and reuse

Original iGrid materials are published with all rights reserved. Copying protected material into another project, redistributing it, or selling it requires prior written permission unless an existing license or applicable law permits the use. The notice explains earlier MIT grants and third-party rights. [Read the full permissions notice](LICENSE).

[Visit the dashboard](https://gmlab.ku.edu.np/iGrid/) · [Grid Modernization Laboratory](https://gmlab.ku.edu.np/) · [License](LICENSE)
