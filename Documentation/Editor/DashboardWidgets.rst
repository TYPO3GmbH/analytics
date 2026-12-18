..  include:: /Includes.rst.txt

..  _dashboard-widgets:

=================
Dashboard widgets
=================

The extension provides four widget types for the TYPO3 dashboard. Each widget
is available in a TYPO3 v13 version (inline dropdowns, AJAX-driven) and a
TYPO3 v14+ version (has a native widget settings panel).

All v14+ widgets share two common settings:

..  list-table::
    :header-rows: 1
    :widths: 25 15 15 45

    *   -   Setting
        -   Type
        -   Default
        -   Description
    *   -   **Title**
        -   string
        -   *(widget default)*
        -   Overrides the widget title shown in the dashboard header.
            Leave empty to use the default.
    *   -   **Show site & period in title**
        -   bool
        -   ``true``
        -   Appends the site name and period in parentheses to the title,
            e.g. :guilabel:`Traffic Sources (My Site · 7 days)`.

..  _widgets-shared-analytics:

Data of the selected site
=========================

A site can use the analytics of an active site. See
:ref:`backend-module`. Then the analytics of the active site contain the data
of both sites. Each widget shows only the data of the pages on the domains of
the selected site. The widget uses the base of the site and the bases of all
site languages. The widget uses only the bases that are valid in the current
application context, not the ``baseVariants``. See
:ref:`backend-module-domains`.

A widget of a site without attached sites shows all data of the analytics, as
the dashboard does. When a site is attached, the widgets of the active site
also show only the data of the domains of the active site. The widgets then
do not show the visits on other domains of the analytics, for example on a
``www`` domain that is not a base of the site. The dashboard shows all data.

..  important::
    A widget selects the pages whose URL contains the domain of the site. The
    domain :samp:`example.com` thus also selects the pages of
    :samp:`example.com.au`. When an active site and its attached site have such
    domains, the widgets of both sites show the data of both domains. Do not
    attach a site with such a domain. Register the site as a new site.

    The URL of a page can also contain the domain of another site in a
    parameter, for example in a return URL. The widgets of that other site
    then also count this page.

A site that shares its analytics with other sites must have a domain in its
base. Without a domain, the widgets of the site show no data.

The :guilabel:`Show in Analytics` link of a widget works like this:

-   For an active site, the link opens the dashboard of this site. The widget
    shows the link only when you have access to the root page of the site.
-   For an attached site, the link opens the dashboard of the active site on
    the same dashboard page as for the active site. The dashboard shows only
    the data of the domain of the attached site. The widget shows the link
    only when you have access to the root page of the active site.
-   For an attached site with languages on other domains, the widget shows
    no link. The link can filter the dashboard by one domain only.
-   The filter of the link applies to this visit only. The dashboard removes
    the filters that you saved before.
-   The filter of the link does not control access. In the dashboard, you
    can remove the filter and see the data of all sites of the analytics.


..  _widget-traffic-graph:

Traffic Graph
=============

..  tabs::

    ..  tab:: Light

        ..  figure:: ../Images/widget-traffic-graph-light.png
            :alt: Traffic Graph widget
            :zoom: gallery
            :gallery: traffic-graph
            :align: center

    ..  tab:: Dark

        ..  figure:: ../Images/widget-traffic-graph-dark.png
            :alt: Traffic Graph (dark)
            :zoom: gallery
            :gallery: traffic-graph
            :align: center

    ..  tab:: With tooltip

        ..  figure:: ../Images/widget-traffic-graph-light-tooltip.png
            :alt: Traffic Graph (with tooltip)
            :zoom: gallery
            :gallery: traffic-graph
            :align: center

    ..  tab:: Metric: Visits

        ..  figure:: ../Images/widget-traffic-graph-single-visits.png
            :alt: Metric: Visits
            :zoom: gallery
            :gallery: traffic-graph
            :align: center

    ..  tab:: Metric: Sessions

        ..  figure:: ../Images/widget-traffic-graph-single-sessions.png
            :alt: Metric: Sessions
            :zoom: gallery
            :gallery: traffic-graph
            :align: center

    ..  tab:: Metric: New visitors

        ..  figure:: ../Images/widget-traffic-graph-single-new-visitors.png
            :alt: Metric: New visitors
            :zoom: gallery
            :gallery: traffic-graph
            :align: center

    ..  tab:: Metric: Returning visitors

        ..  figure:: ../Images/widget-traffic-graph-single-returning.png
            :alt: Metric: Returning visitors
            :zoom: gallery
            :gallery: traffic-graph
            :align: center

    ..  tab:: Metric: Total visitors

        ..  figure:: ../Images/widget-traffic-graph-single-total.png
            :alt: Metric: Total visitors
            :zoom: gallery
            :gallery: traffic-graph
            :align: center

Displays a full-width line chart of daily visit counts for a configured site
over the selected period. A :guilabel:`Show in Analytics` link opens the main
analytics dashboard.

Each metric in the legend (**Visits**, **Sessions**, **New visitors**,
**Returning visitors**, **Total visitors**) can be toggled on and off
by clicking its legend button — useful for focusing on a single
data series. The y-axis rescales automatically to the visible data range when
series are toggled. Hovering over the chart reveals a tooltip with exact values
for that date.

Widget settings (v14+): **Site**, **Period** (days).


..  _widget-site-performance:

Site Performance
================

..  tabs::

    ..  tab:: Light mode

        ..  figure:: ../Images/widget-site-performance-light.png
            :alt: Site Performance widget (light)
            :zoom: gallery
            :gallery: site-performance
            :align: center

    ..  tab:: Dark mode

        ..  figure:: ../Images/widget-site-performance-dark.png
            :alt: Site Performance widget (dark)
            :zoom: gallery
            :gallery: site-performance
            :align: center

The widget shows four metrics of the selected site:

-   **Views**: the number of page views
-   **Visitors**: the number of unique visitors
-   **Bounce rate**: the percentage of sessions that ended after one page
-   **Avg. time on page**: the average time that visitors view a page

Each metric shows these items:

-   The value for the selected period
-   The trend compared to the previous period of the same length
-   A short description
-   The values of today and yesterday, and the peak value of the period
-   A chart with one value for each day

The trend can show these items:

-   **+n** or **−n**: the value went up or down.
-   **±0**: the value did not change.
-   An info icon: there is no value to compare with. Move the pointer onto the
    icon or select the icon with the keyboard to show the reason. For example,
    the previous period had no visits.

The trend of the bounce rate shows percentage points.

The :guilabel:`Show all` button opens the analytics dashboard.

Widget settings (v14+): **Site**, **Period** (days).


..  _widget-top-pages:

Top Pages
=========

..  tabs::

    ..  tab:: Light mode

        ..  figure:: ../Images/widget-top-pages-light.png
            :alt: Top Pages widget (light)
            :zoom: gallery
            :gallery: top-pages
            :align: center

    ..  tab:: Dark mode

        ..  figure:: ../Images/widget-top-pages-dark.png
            :alt: Top Pages widget (dark)
            :zoom: gallery
            :gallery: top-pages
            :align: center

Displays a ranked list of the most-visited pages for a configured site. Each
row shows the page title, URL, and view count. A :guilabel:`Show all` link
leads to the pages view of the analytics dashboard.

Widget settings (v14+): **Site**, **Period** (days), **Limit** (number of
pages shown).


..  _widget-traffic-sources:

Traffic Sources
===============

Displays a breakdown of incoming traffic by channel, browser, device type, or
country. Entries outside the top results are aggregated into an "Others" row.
Donut charts support hover interaction: hovering over a segment pulls
it out slightly and shows a tooltip with the session count, percentage, and
comparison with the previous period.

In **TYPO3 v14+**, four separate widgets are registered — one per section:

..  list-table::
    :header-rows: 1
    :widths: 40 30 30

    *   -   Widget
        -   Section
        -   Default chart type
    *   -   Traffic Sources: Channel
        -   Channel
        -   List
    *   -   Traffic Sources: Devices
        -   Devices
        -   Donut
    *   -   Traffic Sources: Browser
        -   Browser
        -   Donut
    *   -   Traffic Sources: Countries
        -   Countries
        -   List

..  tabs::

    ..  tab:: Channel

        ..  tabs::

            ..  tab:: Light

                ..  figure:: ../Images/widget-traffic-sources-channel-light.png
                    :alt: Channel widget
                    :zoom: gallery
                    :class: with-border with-shadow
                    :gallery: traffic-sources
                    :align: center

            ..  tab:: Dark

                ..  figure:: ../Images/widget-traffic-sources-channel-dark.png
                    :alt: Channel (dark)
                    :zoom: gallery
                    :class: with-border with-shadow
                    :gallery: traffic-sources
                    :align: center

            ..  tab:: With tooltip

                ..  figure:: ../Images/widget-traffic-sources-channel-light-tooltip.png
                    :alt: Channel (with tooltip)
                    :zoom: gallery
                    :class: with-border with-shadow
                    :gallery: traffic-sources
                    :align: center

    ..  tab:: Browser

        ..  tabs::

            ..  tab:: Light

                ..  figure:: ../Images/widget-traffic-sources-browser-light.png
                    :alt: Browser widget
                    :zoom: gallery
                    :class: with-border with-shadow
                    :gallery: traffic-sources
                    :align: center

            ..  tab:: Dark

                ..  figure:: ../Images/widget-traffic-sources-browser-dark.png
                    :alt: Browser (dark)
                    :zoom: gallery
                    :class: with-border with-shadow
                    :gallery: traffic-sources
                    :align: center

            ..  tab:: With tooltip

                ..  figure:: ../Images/widget-traffic-sources-browser-light-tooltip.png
                    :alt: Browser (with tooltip)
                    :zoom: gallery
                    :class: with-border with-shadow
                    :gallery: traffic-sources
                    :align: center

    ..  tab:: Devices

        ..  tabs::

            ..  tab:: Light

                ..  figure:: ../Images/widget-traffic-sources-devices-light.png
                    :alt: Devices widget
                    :zoom: gallery
                    :class: with-border with-shadow
                    :gallery: traffic-sources
                    :align: center

            ..  tab:: Dark

                ..  figure:: ../Images/widget-traffic-sources-devices-dark.png
                    :alt: Devices (dark)
                    :zoom: gallery
                    :class: with-border with-shadow
                    :gallery: traffic-sources
                    :align: center

            ..  tab:: With tooltip

                ..  figure:: ../Images/widget-traffic-sources-devices-light-tooltip.png
                    :alt: Devices (with tooltip)
                    :zoom: gallery
                    :class: with-border with-shadow
                    :gallery: traffic-sources
                    :align: center

    ..  tab:: Countries

        ..  tabs::

            ..  tab:: Light

                ..  figure:: ../Images/widget-traffic-sources-countries-light.png
                    :alt: Countries widget
                    :zoom: gallery
                    :class: with-border with-shadow
                    :gallery: traffic-sources
                    :align: center

            ..  tab:: Dark

                ..  figure:: ../Images/widget-traffic-sources-countries-dark.png
                    :alt: Countries (dark)
                    :zoom: gallery
                    :class: with-border with-shadow
                    :gallery: traffic-sources
                    :align: center

            ..  tab:: With tooltip

                ..  figure:: ../Images/widget-traffic-sources-countries-light-tooltip.png
                    :alt: Countries (with tooltip)
                    :zoom: gallery
                    :class: with-border with-shadow
                    :gallery: traffic-sources
                    :align: center

Widget settings (v14+):

..  list-table::
    :header-rows: 1
    :widths: 25 15 20 40

    *   -   Setting
        -   Type
        -   Default
        -   Description
    *   -   **Site**
        -   string
        -   first registered site
        -   Site to display data for.
    *   -   **Period**
        -   int
        -   ``dashboardDefaultPeriod``
        -   Time window in days.
    *   -   **Chart type**
        -   enum
        -   *(per widget)*
        -   Display as ``list`` (progress bars) or ``donut``
            (SVG donut chart, top 5 + aggregated "Other").

In **TYPO3 v13**, the four sections are stacked vertically inside a single
widget. Select the site and the period in the inline dropdowns.


..  _dashboard-presets:

Dashboard presets
=================

..  figure:: /Images/dashboard-preset.png
    :alt: The Add Dashboard modal showing the Analytics Overview preset
    :zoom: lightbox

    Select the Analytics Overview preset to add an analytics dashboard

The extension ships a ready-made dashboard preset called **Analytics Overview**.
It can be selected when creating a new dashboard via the
:guilabel:`Add dashboard` wizard. It pre-populates the dashboard with
available analytics widgets:

*   Traffic Graph
*   Site Performance
*   Top Pages
*   Traffic Sources (v13: combined widget; v14+: Channel, Devices, Browser,
    Countries)

The preset is a convenient starting point. Widgets can be removed, reordered,
or supplemented with other TYPO3 dashboard widgets after creation.


