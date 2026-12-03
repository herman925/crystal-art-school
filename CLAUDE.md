# Crystal Art School

WordPress is the deliverable. The static prototype records the agreed design. A later written instruction from Crystal overrides the Design Direction only for the item she named.

## Skill routing

When a request matches an available skill, invoke it with the Skill tool as your first action.

- Ideas and brainstorming → `/office-hours`. Architecture review → `/plan-eng-review`.
- Bugs and errors → `/investigate`. Site QA → `/qa`. Diff review → `/review`.
- Ship, deploy, push or open a PR → `/ship`. Post-release docs → `/document-release`.
- Design system or brand → `/design-consultation`. Visual audit or polish → `/design-review`.
- Weekly retrospective → `/retro`. Save or resume work → `/checkpoint`. Code health → `/health`.

Other Gstack commands include `/plan-ceo-review`, `/plan-design-review`, `/design-shotgun`, `/design-html`, `/land-and-deploy`, `/canary`, `/benchmark`, `/connect-chrome`, `/qa-only`, `/setup-browser-cookies`, `/setup-deploy`, `/codex`, `/cso`, `/autoplan`, `/plan-devex-review`, `/devex-review`, `/careful`, `/freeze`, `/guard`, `/unfreeze`, `/gstack-upgrade` and `/learn`.

## Project references

- **Design and scope.** Start with the [developer wiki](docs/README.md) for the prototype and the local-only Design Direction. For prior decisions, including the editable three-slide hero and removal of membership tiers, read the [dated decision log](docs/agents/decision-log.md).
- **WordPress editing.** Check the [handoff](docs/HANDOFF.md) for architecture and the [CMS allowlist decision](docs/adr/0001-cms-editable-whitelist.md) and [editability register](docs/EDITABILITY-REGISTER.md) for field-level grants and later owner overrides. The client’s Tutor workflows are in the [course](docs-site/site/courses.md) and [lesson](docs-site/site/lessons.md) guides.
- **WordPress and Tutor testing.** Use the [synthetic local runtime guide](tests/local-runtime/README.md) for the loopback stack, checkout selection and retained volumes. For Tutor vendor changes, check the [patch inventory and regression tests](tools/vendor-patches/README.md) and [native order ID hash manifest](tools/vendor-patches/tutor-4.1.3-native-order-ids.json). For the Bunny uploader’s vendored client, check its [release hashes](wp-content/plugins/cas-bunny-uploader/vendor/README.md).
- **Deployments.** Use [Deploy & Ops](docs/09-deploy.md) for the prototype, the [theme release record](docs/DESKTOP-PROTOTYPE-PARITY-2026-11-01.md#release-record) for WordPress preimage, backup and readback checks, and the [website guide release instructions](docs-site/README.md) for the gated guide.
- **Incidents and plugin upgrades.** Consult the [Tutor security incident](docs/incidents/2026-09-21-tutor-object-injection.md), [PHP log incident and operational holds](docs/incidents/2026-10-19-php-log-growth.md) and [plugin upgrade runbook](docs/runbooks/plugin-security-upgrade.md) before planning affected operations. Past release approvals apply only to their recorded scope.
