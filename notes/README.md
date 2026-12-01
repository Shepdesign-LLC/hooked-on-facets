# Working notes

Internal notes for whoever works on this repository next, human or agent. One page per
area, written while working in it: what the code does that isn't obvious, and the traps
that cost time.

These are not the product docs. `docs/` is published to the public GitHub Wiki by
`.github/workflows/sync-wiki.yml`; `notes/` is never published and is excluded from
the release zip (`.gitattributes`).

## Pages

- [Release process](release.md): version bump, release workflow, notes, pre-releases
- [Admin REST API](admin-rest-api.md): how the admin calls the REST API, and two bugs
- [Design tokens](design-tokens.md): where defaults come from and how they reach the front end
- [Local WordPress](local-wordpress.md): running the plugin in Docker, here and in the cloud sandbox
- [Coming-soon site](coming-soon-site.md): the `site/hof-coming-soon` plugin
- [Repo conventions](repo-conventions.md): PR titles, branches, ignored paths

## Page format

Each page lists the files it describes under **Sources** and the commit it was last
checked against. A trap starts with "⚠️". When you change code a page describes, update
the page in the same commit.
