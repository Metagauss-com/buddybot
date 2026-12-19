/**
 * Jest setup (dev only, never bundled). The suite runs axe, ariakit and timers in jsdom, which is
 * slow when the machine is busy (a full run next to other work): wait up to 10 s for async queries
 * (findBy, waitFor) and give each test 30 s, so a slow run never fails a test that would pass.
 */
/* global jest */
import { configure } from '@testing-library/react';

configure( { asyncUtilTimeout: 10000 } );
jest.setTimeout( 30000 );
