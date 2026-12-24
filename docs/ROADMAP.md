# Roadmap: deliberately out of scope for v1

Each item says why it is out and what would bring it in. None of it is promised.

| Feature | Why not in v1 | Needed when |
|---|---|---|
| Kubernetes | two VMs are enough; one operator; Compose is easier to reason about and to restore | more than ~4 judge hosts, or the university hosts everything on a cluster already |
| More services than described | every split adds failure modes (ADR-0001) | a module needs separate scaling or a separate team |
| Interactive problems | needs a second sandboxed process talking to the solution over pipes, with fair time accounting for both | a course needs them; the runner design leaves room (two boxes, pipes between them) |
| Payments | a university tool, no paid tier | never, unless the project becomes a product |
| Mobile app | the web UI is responsive; `/api/v1` exists | measured mobile usage above roughly a third of sessions |
| Forum | clarifications to the jury cover contests; courses have their own channels | requested by teachers for practice discussions |
| AI hints | changes what a contest measures; a policy decision for teachers, not a feature | a course explicitly wants it and defines the rules |
| University single sign-on | needs an agreement with university IT | the university provides an identity provider and approves the integration |
| Passkeys (WebAuthn) | Fortify supports them, but the brief asks for password + TOTP; another credential type is more to secure and support | owner asks for it, or the university requires phishing-resistant sign-in |
