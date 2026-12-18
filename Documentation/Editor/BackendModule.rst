..  include:: /Includes.rst.txt

..  _backend-module:

==============
Backend module
==============

..  tabs::

    ..  tab:: Light

        ..  figure:: /Images/backend-module-active-light.png
            :alt: The analytics backend module with an active site card in light mode
            :zoom: gallery
            :gallery: backend-module
            :align: center

    ..  tab:: Dark

        ..  figure:: /Images/backend-module-active-dark.png
            :alt: The analytics backend module with an active site card in dark mode
            :zoom: gallery
            :gallery: backend-module
            :align: center

The :guilabel:`Sites > TYPO3 Analytics` module shows all configured TYPO3 sites and
their analytics status. The module puts the sites into two groups:

-   **Active sites**
-   **Inactive sites**

Click the title of a group to collapse or expand the group. The group
**Inactive sites** is collapsed by default. The module keeps the collapsed
state for each backend user.

Plans
=====

The top of the module shows the available subscription plans with prices and
features. Use the toggle to switch between monthly and yearly billing. The
module gets the plans and prices live from the TYPO3 Analytics API.

Click :guilabel:`Our plans` or :guilabel:`Hide price info` to collapse the
plans. The module keeps the collapsed state for each backend user.


Site list
=========

Each group shows its sites in a table with these columns:

-   **Site**: the site name and the site identifier
-   **Domain**: the base URL of the site
-   **Status**: :guilabel:`Active`, :guilabel:`Pending`, :guilabel:`Inactive`
    or :guilabel:`Cancelled`. A site attached to an active site shows
    :guilabel:`Attached`.
-   **Credits**: the used and the available credits, if the plan has a limit

Click the arrow in front of the site name to show the details of the site:

-   Site title
-   Website ID (once registered)
-   Package
-   :guilabel:`Valid until`
-   Reset date of the credits
-   Date and time of the last status update

The module shows dates in the language of the backend user.

When the credits of a site are low or used up, the row has a warning color.
The details of this site are open by default and show a message with a link
to :guilabel:`Manage plan`.

..  tabs::

    ..  tab:: Active site Light

        ..  figure:: /Images/active-site-card-light.png
            :alt: Site list with the details of an active site in light mode
            :zoom: gallery
            :gallery: site-card
            :align: center

    ..  tab:: Active site Dark

        ..  figure:: /Images/active-site-card-dark.png
            :alt: Site list with the details of an active site in dark mode
            :zoom: gallery
            :gallery: site-card
            :align: center

The row of an **active site** also shows these buttons:

-   :guilabel:`Dashboard`: opens the analytics dashboard in an iframe in the
    TYPO3 backend.
-   :guilabel:`Manage plan`: opens the page to upgrade or change the
    subscription. A site without an active plan shows
    :guilabel:`Subscribe plan`.
-   :guilabel:`Refresh status`: gets a new status from the API. This button
    ignores the status cache of 24 hours. It also updates the whitelisted
    domains of the site and of its attached sites. See
    :ref:`backend-module-domains`.


..  note::
    The :guilabel:`Manage plan` link and :guilabel:`Refresh status` button are
    only available to backend administrators and users with
    **Analytics Manager** access. See :ref:`access-control`.


Registration
============

You can register a site in two ways:

-   **Register as a new site**: the site gets its own analytics, plan and
    credits.
-   **Attach to an active site**: the site uses the analytics, the plan
    and the credits of an active site. All data goes into the analytics of
    the active site.

The module shows the choice only when there is an active site. Without an
active site, the module shows the e-mail field directly.

You can attach only a site with its own domain without a path, for example
:samp:`https://shop.example.com/`. You cannot attach these sites:

-   A site with a path in its base, for example :samp:`https://example.org/a/`.
-   A site whose domain another site of the TYPO3 instance also uses. This
    rule also applies to the domains of the languages of the site. The module
    checks all sites, also the sites that you cannot access.

For such a site, the module shows a hint and only the e-mail field. Register
the site as a new site. The site then gets its own tracking code.

Also do not attach a site when one domain is the start of another domain. This
rule applies to the domains of the site, of the active site and of the other
attached sites of the active site, in both directions. Examples:

-   :samp:`example.com` and :samp:`example.com.au`
-   :samp:`example.com` and :samp:`example.community`

The module does not prevent this. See :ref:`widgets-shared-analytics`.

..  _backend-module-domains:

Domains of a site
-----------------

The module uses only the bases that are valid in the current application
context:

-   When you register a site as a new site, the module sends the domain of
    the site base. This domain is the primary domain of the analytics. Then the
    module adds the other domains of the languages to the whitelisted domains.
-   When you attach a site, the module adds the domain of the site base and
    the domains of the languages to the whitelisted domains of the active site.

..  important::
    The module does not use the ``baseVariants`` of the site or of its
    languages. Example: you register a site in the ``Development`` context.
    Then the module sends the domain of the development base, not the domain
    of the live website. Register or attach a site only in the application
    context of the live website.

..  _backend-module-domains-update:

Update the whitelisted domains
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

When you add a language with a new domain or change the domain of a language,
the whitelisted domains do not change at once. The site list shows the badge
:guilabel:`Domains changed` next to the domain of the site.

To update the whitelisted domains, click :guilabel:`Refresh status` in the row
of the active site. The module then does these steps for the active site and
for each of its attached sites:

-   It adds the domains of the site that are not on the whitelisted domains.
-   It removes the domains that it added before and that the site no longer
    has.

A domain that was on the whitelisted domains before stays on the list. The
module removes only the domains that it added itself. A domain that another
site of the same analytics needs also stays on the list.

The module does not add these domains, because the API does not accept them:

-   The primary domain of the analytics.
-   A domain without a dot, for example :samp:`localhost`.
-   An IP address.

You can also add the missing domains with a console command, for example
after a deployment:

..  code-block:: bash

    vendor/bin/typo3 analytics:whitelist:sync

The command updates all active sites and their attached sites. To update only
one active site and its attached sites, give the identifier of the active site:

..  code-block:: bash

    vendor/bin/typo3 analytics:whitelist:sync main-site

The command only adds domains. It does not remove a domain that a site no
longer has. The site list then shows the badge :guilabel:`Domains changed`
until you click :guilabel:`Refresh status`.

..  important::
    Run the command in the same application context as the web server. The
    ``baseVariants`` of a site can depend on the application context. In a
    different context, the command adds the domains of other bases, for example
    of a development system.

..  note::
    The primary domain of the analytics is the domain of the site base at the
    registration. If you change the domain of the base of an active site
    later, the analytics keep the old domain as primary domain. The module
    adds the new domain to the whitelisted domains.

..  important::
    The site data of the extension belong to one TYPO3 instance. Do not copy
    the site data to another instance, for example from the live website to a
    staging system. A status refresh on the other instance changes the
    whitelisted domains of the live website.

Register as a new site
----------------------

#.  In the group **Inactive sites**, find the site.
#.  Click :guilabel:`Register`. The details of the site open and show the
    registration form.
#.  Select :guilabel:`Register as a new site`.
#.  Enter an e-mail address.
#.  Click :guilabel:`Register`.

The module connects the site with the TYPO3 Analytics API. After the
confirmation, the extension adds the tracking script to all frontend pages of
the site.

Attach to an active site
------------------------

Use this option for a second domain of the same project, for example a shop
or a landing page.

#.  In the group **Inactive sites**, find the site.
#.  Click :guilabel:`Register`. The details of the site open and show the
    registration form.
#.  Select :guilabel:`Attach to an active site`.
#.  Select the active site.
#.  Click :guilabel:`Attach`. A confirmation dialog opens.
#.  Read the message and click :guilabel:`Attach`.

..  important::
    You cannot move the data of the attached site to separate analytics later.
    When you detach the site, the data from before the detach stays in the
    analytics of the active site.

The module attaches the site: it adds the domain of the site and the domains
of its languages to the whitelisted domains of the active site. The extension
adds the tracking script of the active site to all frontend pages of the site.

..  note::
    If you add a language with a new domain later, click
    :guilabel:`Refresh status` in the row of the active site. See
    :ref:`backend-module-domains-update`.

..  note::
    An attached site can have a different website than its active site, for
    example after a manual change of the site data. Then click
    :guilabel:`Refresh status` in the row of the active site. The module
    adds the domains to the website of the active site and then removes them
    from the old website. If the module cannot add the domains, the site stays
    attached to the old website. The next refresh tries again.

The attached site then shows in an indented row directly below the active site.
The row shows the status :guilabel:`Attached` and the :guilabel:`Detach` button.

If you have no access to the active site, the attached site keeps a row of its
own.

An attached site has no analytics of its own. The data of the attached site is part
of the analytics of the active site:

-   The row of the attached site shows no credits and no credit warnings.
-   The row of the attached site has no :guilabel:`Dashboard` button and no
    :guilabel:`Manage plan` button. Use the buttons of the active site.
-   The site menu in the module header does not show the attached site.
-   The dashboard widgets show the attached site. A widget shows only the data
    of the pages on the domains of the selected site. For an attached site with
    one domain, :guilabel:`Show in Analytics` opens the same dashboard page
    as for the active site, with a filter for this domain. See
    :ref:`widgets-shared-analytics`.
-   The page performance bar shows the data of each page of the attached site.
    :guilabel:`Show in Analytics` opens the dashboard of the active site.
-   You cannot attach a site to an attached site.

..  note::
    Attach a site only when each site has its live domains in its bases.
    When the active site or the attached site has more live domains, for
    example a ``www`` domain that is not a base, the widgets do not show the
    visits on these domains. Then do not attach the site. Register it as a
    new site. See :ref:`widgets-shared-analytics`.

..  note::
    Both sites use one plan. Visits on the attached site use the
    credits of the active site.

..  important::
    The domain filter does not control access. A user with access to the
    active site can open the dashboard of the active site. The dashboard
    shows the data of the active site and of all its attached sites. The
    user can remove the domain filter in the dashboard. Give access to the
    root page of the active site only to users who may see the data of all
    its attached sites. To keep the data of a site separate, register the
    site as a new site.

Detach an attached site
-----------------------

To stop an attached site from using the analytics of the active site, do these
steps:

#.  In the group **Active sites**, find the attached site below its active site.
#.  In the row of the attached site, click :guilabel:`Detach`.
#.  Click :guilabel:`Detach` in the confirmation dialog.

The module removes the domains that it added at the attach from the whitelisted
domains of the active site. Then it removes the analytics settings from the
site. The site stops tracking and shows in the group **Inactive sites** again.
You can register the site or attach it to an active site again later.

..  note::
    A domain that was on the whitelisted domains before the attach stays on
    the list when you detach the site.

..  figure:: /Images/backend-module-registration.png
    :alt: The email address field and Register button in the analytics backend module
    :zoom: lightbox

    Enter an email address and click on the Register button

..  note::
    Registration is only available to backend administrators and users with
    **Analytics Manager** access. See :ref:`access-control`.


TYPO3 Analytics Web Dashboard
=============================

The :guilabel:`Dashboard` button opens the TYPO3 Analytics web dashboard. It is
an embedded iframe inside the TYPO3 backend. Here you can see all the analytics data for a selected
site without having to leave TYPO3.

..  figure:: /Images/analytics-web-dashboard.png
    :alt: The TYPO3 Analytics web dashboard
    :zoom: lightbox

    The TYPO3 Analytics web dashboard

Users without Analytics Manager access are granted a read-only watcher link. They can view the
dashboard but cannot make changes to the analytics configuration.
