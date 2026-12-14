..  include:: /Includes.rst.txt

..  _configuration:

=============
Configuration
=============

Configure the following settings in the extension configuration:

*   TYPO3 v13: :guilabel:`Admin Tools > Settings > Extension Configuration > analytics`
*   TYPO3 v14: :guilabel:`System > Settings > Extension Configuration > analytics`

Alternatively, you can set them in the configuration overrides file
:file:`config/system/additional.php`:

..  code-block:: php

    $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['analytics']['settingName'] = 'value';


..  confval-menu::
    :display: table
    :type:
    :default:

    ..  confval:: dashboardPeriods
        :type: string
        :default: `7,14,30`

        A comma-separated list of time periods (in days) for
        dashboard widget dropdowns and the Page Performance Bar. They
        must be positive integers.

    ..  confval:: dashboardDefaultPeriod
        :type: int
        :default: `7`

        A time period (in days) that is pre-selected in dropdowns for dashboard
        widgets and the Page Performance Bar. It must be one of the values defined
        in
        :confval:`dashboardPeriods` (above).

    ..  confval:: pageAnalyticsCacheTtl
        :type: int
        :default: `3600`

        Lifetime (in seconds) for analytics data caches (page metrics,
        top pages, site performance, traffic graph, traffic sources, and plans).
        Increase this value to reduce API calls in high-traffic backend
        installations.

    ..  confval:: demoData
        :type: bool
        :default: `0`

        If enabled, replaces analytics API calls with static demo data.
        Will only take effect if the application context is set to
        :php:`Development`. Use it to explore the analytics widgets and
        module without needing an analytics account.

    ..  confval:: siteDataPath
        :type: string
        :default: (empty)

        Directory for the data that the extension writes for each site:
        credentials, tracking code and API key. The extension writes one file
        per site, :file:`<siteDataPath>/<identifier>.yaml`. A relative path
        starts at the project root.

        We recommend :file:`config/analytics`.

        The extension reads the data only from this file. In classic mode (no
        Composer), deny web access to the directory. See :ref:`installation`
        for the setup.

        Without a value, the extension writes the data into
        :file:`config/sites/<identifier>/settings.yaml`. This keeps existing
        installations working. For new installations, set a value.

Dashboard settings
==================

**Example — setting time periods:**

..  code-block:: php

    $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['analytics']['dashboardPeriods'] = '7,30,90';
    $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['analytics']['dashboardDefaultPeriod'] = 30;


Cache settings
==============

**Example — setting a long cache lifetime:**

..  code-block:: php

    $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['analytics']['pageAnalyticsCacheTtl'] = 7200;


Site data settings
==================

**Example — keep the site data outside of settings.yaml:**

..  code-block:: php

    $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['analytics']['siteDataPath'] = 'config/analytics';

**Example — use an environment variable:**

..  code-block:: php
    :caption: config/system/additional.php

    $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['analytics']['siteDataPath'] = getenv('ANALYTICS_SITE_DATA_PATH') ?: 'config/analytics';


Development settings
====================

**Example — enabling demo data:**

..  code-block:: php

    $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['analytics']['demoData'] = true;


..  _configuration-content-security-policy:

Content-Security-Policy
=======================

The extension adds the tracking code to each frontend page of a site with
active tracking. TYPO3 renders the script before :code:`</body>` with the nonce
of the Content-Security-Policy.

The script loads :file:`main.js` from :code:`https://dashboard.analytics.typo3.com`.
The extension adds this host to these directives of the frontend policy:

*   :code:`script-src`
*   :code:`style-src`
*   :code:`connect-src`

When the policy does not have one of these directives, TYPO3 creates it with
the sources of :code:`default-src`. If your policy has no :code:`default-src`,
the new directive contains only the dashboard host. Then the browser blocks all
other sources of this type. Make sure that your policy has a :code:`default-src`.

If the :file:`csp.yaml` of a site sets :code:`inheritDefault: false`, TYPO3 does
not apply the policy of the extension. Then add the dashboard host to these
directives in the :file:`csp.yaml` of the site.

The page cache contains the tracking code. When the status or the tracking code
of a site changes, the extension removes the pages of this site from the page
cache.

With an active Content-Security-Policy, each page with the tracking code uses a
nonce. TYPO3 then sends no client cache headers for this page, also with
:code:`config.sendCacheHeaders = 1`.

The tracking code is part of the page that TYPO3 renders. Pages with
:code:`config.disableAllHeaderCode = 1` do not get the tracking code.
