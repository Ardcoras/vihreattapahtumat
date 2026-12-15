# iCal feeds

`/events.ics` exports events as an iCal feed. Filter by official region, city,
or organiser IDs using the `region`, `city`, and `organiser` query parameters.
The feed includes published events visible to anonymous visitors and supports
cross-origin browser requests without credentials.

Repeat a parameter to include events matching **any** of its values:

```text
/events.ics?region=1&region=2
/events.ics?city=91&city=49
/events.ics?organiser=101&organiser=102
/events.ics?city=853&organiser=110
```

Array notation such as `region[]=1&region[]=2` is also supported. Location and
organiser filters retain their existing OR behavior across different parameters.
For example, `city=853&organiser=110` includes events in city 853 or from
organiser 110. Parent-organisation matching is included when the organisation
hierarchy field is configured; direct organiser filtering also works without it.

Each public organiser has its own `X-ORGANISER` line in the event, with its name
and, when available, its numeric official ID in `X-ORGANISER-ID`. A shared event
can have several of these lines.

```text
X-ORGANISER;X-ORGANISER-ID=101:First organiser
X-ORGANISER;X-ORGANISER-ID=102:Second organiser
```
