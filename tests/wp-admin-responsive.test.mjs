import { casesFor } from './support/unit.mjs';

const check = casesFor('admin/responsive');

check(
    84,
    'drawerState',
    "Entering the compact layout closes the drawer without losing the desktop preference.",
    {
        "compact": true,
        "collapsed": false,
        "open": false,
        "event": "resize"
    },
    {
        "collapsed": false,
        "open": false,
        "trap": false,
        "focus": null
    },
);

check(
    84,
    'drawerState',
    "Opening the compact sidebar moves focus inside and activates focus containment.",
    {
        "compact": true,
        "collapsed": true,
        "open": false,
        "event": "toggle"
    },
    {
        "collapsed": true,
        "open": true,
        "trap": true,
        "focus": "drawer"
    },
);

check(
    84,
    'drawerState',
    "Escape closes an open drawer and restores focus to its button.",
    {
        "compact": true,
        "collapsed": false,
        "open": true,
        "event": "escape"
    },
    {
        "collapsed": false,
        "open": false,
        "trap": false,
        "focus": "toggle"
    },
);

check(
    84,
    'drawerState',
    "The desktop toggle collapses the rail without trapping focus.",
    {
        "compact": false,
        "collapsed": false,
        "open": false,
        "event": "toggle"
    },
    {
        "collapsed": true,
        "open": false,
        "trap": false,
        "focus": null
    },
);
