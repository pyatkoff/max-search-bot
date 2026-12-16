"""Fixed offline checkpoints for the loopback PHP reader. No external paths or grants."""
import sys

from run_manager3_app_delivery import Delivery


def main():
    case = Delivery()
    try:
        case.setUp()
        owner = case.decision['publisher']
        profile = case.full_profile(owner['base'], 16)
        writer = case.registry.parent / 'app-writer-state.json'
        receipt = writer.read_bytes()
        print(case.app.parent / 'http', flush=True)
        for sequence, step in enumerate(('publish', 'restore'), 1):
            command = sys.stdin.readline()
            if not command:
                return
            case.assertEqual(command.rstrip(), step)
            result = case.rotate(profile, step, 'bundled', sequence, channel=True, independent=True)
            case.assertEqual(result['target'], profile['version'] if step == 'publish' else 'bundled')
            case.assertEqual(result['served'], result['retained'])
            case.assertEqual(writer.read_bytes(), receipt)
            print(step, flush=True)
        # Keep the read fixture alive until its final response has been checked.
        case.assertEqual(sys.stdin.readline(), '')
    finally:
        case.doCleanups()


if __name__ == '__main__':
    main()
