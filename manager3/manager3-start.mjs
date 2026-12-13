import {mountManager3Inbox} from './manager3-inbox.mjs';
import {connectManager3} from './manager3-transport.mjs';

// For the protected host only. Loading this module does not start a read.
export function startManager3(root, sessionEvents = new EventTarget()) {
  return mountManager3Inbox(root,{connect:connectManager3,sessionEvents});
}
