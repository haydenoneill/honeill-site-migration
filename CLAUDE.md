# Honeill Site Migration

A WordPress plugin, part of the HON plugin suite (workspace project 08, ADR 0019). It can overwrite a whole site: safety and security come before everything else.

- **Stage:** design. `docs/requirements.md`, `docs/threat-model.md`, `docs/architecture.md` and ADRs 0001–0011 are signed off; read them before any work. Milestone 1 spikes are done (results in `docs/spikes/` and `docs/benchmarks.md`; clean-up rules in `docs/spikes/README.md`). Now: the screens. No plugin code, dependencies or scaffolding until scaffolding is approved. Spike code is throwaway, on `spike/…` branches, never merged; only results in `docs/spikes/` are.
- Follow the workspace [WordPress plugin standard](https://github.com/haydenoneill/personal-workspace/blob/main/docs/wordpress-plugin-standard.md) and ADR 0013 (names, structure, Help tab, shared files). Prefix to be fixed at scaffolding.
- PHP 8.1+. British English. Nothing is copied from WP Migrate or any other plugin, and its name and branding are never used.
- Docs change in the same change as the code they describe.
