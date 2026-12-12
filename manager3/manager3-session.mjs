// BroadcastChannel is confined to the browser's origin and storage partition.
// A storage event would also disclose the sending document's URL.
function openChannel(page) {
  const origin = page.location.origin;
  if (!origin || origin === 'null' || page.origin === 'null') throw new Error('manager_session_unavailable');
  return new page.BroadcastChannel('anytour.manager.session.v1');
}

/**
 * Subscribe before admitting a view. If this throws, keep the view closed.
 * The session owner revokes local access and handles page lifetime separately.
 */
export function watchManagerSession(page, revoke) {
  let channel;
  try {
    if (typeof revoke !== 'function') throw new Error('manager_session_unavailable');
    channel = openChannel(page);
    channel.onmessage = event => {
      if (channel && event.data === null) revoke();
    };
    channel.onmessageerror = () => {
      if (channel) revoke();
    };
  } catch {
    channel?.close();
    throw new Error('manager_session_unavailable');
  }
  return () => {
    if (!channel) return;
    channel.onmessage = channel.onmessageerror = null;
    channel.close();
    channel = null;
  };
}

// Signal only invalidation. Success means queued, never acknowledgement by a tab.
export function announceManagerSessionChange(page) {
  let channel;
  try {
    channel = openChannel(page);
    channel.postMessage(null);
    return true;
  } catch {
    return false;
  } finally {
    channel?.close();
  }
}
