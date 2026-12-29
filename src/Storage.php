<?php

declare(strict_types=1);

namespace PlainShow\Install;

/**
 * Where the files that grow go (Cloud's files, LaTeX projects, the blog's
 * uploads, the Assistant's model): a data drive when the server has one, so
 * the system disk stays free. Only mounted drives are used; nothing is ever
 * formatted, mounted or moved here.
 */
final class Storage
{
    /** The folder made on a data drive. */
    public const FOLDER = 'plainshow';

    /** File systems that keep the owners and modes of files, which Cloud needs. */
    private const TYPES = ['ext2', 'ext3', 'ext4', 'xfs', 'btrfs', 'zfs', 'f2fs', 'bcachefs'];

    /** Smaller drives are not worth moving to. */
    private const LEAST = 20 * 1024 ** 3;

    /** @return list<array{path: string, free: int, size: int, source: string}> data drives, the most free space first */
    public static function drives(): array
    {
        if (! Shell::exists('findmnt') || ! Shell::exists('lsblk')) {
            return [];
        }
        $list = json_decode(Shell::run(['findmnt', '-J', '-b', '-l', '--real', '-o', 'TARGET,SOURCE,FSTYPE,OPTIONS,AVAIL,SIZE']), true)['filesystems'] ?? [];
        $fstab = Shell::ok(['findmnt', '--fstab']) ? json_decode(Shell::run(['findmnt', '--fstab', '-J', '-l', '-o', 'TARGET']), true)['filesystems'] ?? [] : [];

        $drives = self::choose($list, array_column($fstab, 'target'), self::disks(...));

        return array_values(array_filter($drives, fn ($drive) => self::open($drive['path'])));
    }

    /**
     * The drives among these mounts. One is left out when it shares a disk with
     * the system, is not mounted again at the next start, or belongs to a desktop session.
     *
     * @param  callable(string): list<string>  $disks  the physical disks under a device
     */
    public static function choose(array $mounts, array $lasting, callable $disks): array
    {
        $system = [];
        foreach ($mounts as $mount) {
            if (in_array($mount['target'], ['/', '/usr', '/var', '/boot'], true)) {
                $system = [...$system, ...$disks((string) $mount['source'])];
            }
        }
        $drives = [];
        foreach ($mounts as $mount) {
            $path = (string) $mount['target'];
            $source = (string) $mount['source'];
            $zfs = $mount['fstype'] === 'zfs';
            if (! in_array($mount['fstype'], self::TYPES, true)
                || ! in_array('rw', explode(',', (string) $mount['options']), true)
                || (int) $mount['avail'] < self::LEAST
                || preg_match('#^/(|usr|var|boot|efi|etc|opt|root|home|tmp|run|proc|sys|dev|snap)$|^/(run|boot|usr|etc|proc|sys|dev|snap|tmp|home|root|var/lib/(docker|containers))/|^/media/[^/]+/.#', $path)
                || (! $zfs && ! in_array($path, $lasting, true))) {
                continue;
            }
            $own = $disks($source);
            if (! $own || array_intersect($own, $system)) {
                continue;
            }
            $key = preg_replace('/\[.*$/', '', $source);
            // One drive can be mounted in several places: its shortest path stands for it.
            if (! isset($drives[$key]) || strlen($path) < strlen($drives[$key]['path'])) {
                $drives[$key] = ['path' => $path, 'free' => (int) $mount['avail'], 'size' => (int) $mount['size'], 'source' => $key];
            }
        }
        usort($drives, fn ($a, $b) => $b['free'] <=> $a['free']);

        return $drives;
    }

    /** The physical disks a device lies on (through partitions, RAID, LVM and encryption). */
    private static function disks(string $source): array
    {
        $device = preg_replace('/\[.*$/', '', $source);
        if (! str_starts_with($device, '/dev/')) {
            // A ZFS pool has no device of its own; its name stands for it.
            return str_starts_with($device, '/') || str_contains($device, ':') || in_array($device, ['overlay', 'none'], true) ? [] : [explode('/', $device)[0]];
        }
        if (! Shell::ok(['lsblk', '-nro', 'NAME', $device])) {
            return [];
        }
        $names = [];
        foreach (explode("\n", trim(Shell::run(['lsblk', '-s', '-nro', 'NAME,TYPE', $device]))) as $line) {
            [$name, $type] = explode(' ', trim($line).' ');
            if (in_array($type, ['disk', 'loop'], true)) {
                $names[] = $name;
            }
        }

        return array_values(array_unique($names));
    }

    /** Whether the web server can walk to this folder: every folder above lets others pass. */
    private static function open(string $path): bool
    {
        for ($at = $path; $at !== '/'; $at = dirname($at)) {
            if (! ((int) @fileperms($at) & 0001)) {
                return false;
            }
        }

        return true;
    }

    /** What is wrong with a folder someone typed, or null when it can be used. */
    public static function problem(string $path): ?string
    {
        if (! preg_match('#^(/[A-Za-z0-9._@+-]+)+$#', $path) || preg_match('#/\.\.?(/|$)#', $path)) {
            return 'Enter a full path such as /mnt/data/plainshow, without spaces.';
        }
        if (preg_match('#^/(usr|boot|efi|etc|bin|sbin|lib|lib64|proc|sys|dev|run|tmp|root|home)(/|$)#', $path)) {
            return 'Choose a folder outside the system\'s own folders.';
        }
        for ($at = $path; ! is_dir($at); $at = dirname($at)) {
            if (file_exists($at)) {
                return "$at is a file.";
            }
        }
        if (! self::open($at)) {
            return "The web server cannot reach $at. Give others the right to pass (chmod o+x).";
        }
        $type = trim(Shell::run(['stat', '-f', '-c', '%T', $at]));

        return in_array($type, ['msdos', 'vfat', 'exfat', 'ntfs', 'fuseblk', 'tmpfs', 'ramfs'], true)
            ? "The drive at $at ($type) cannot keep file owners. Use one with ext4, xfs or btrfs." : null;
    }

    /** The best place without asking: the data drive with the most free space, else the system disk. */
    public static function automatic(): string
    {
        $drive = self::drives()[0] ?? null;

        return $drive && $drive['free'] > (float) @disk_free_space(is_dir(Steps::SRV) ? Steps::SRV : '/') ? $drive['path'].'/'.self::FOLDER : Steps::SRV;
    }

    /** The mount a folder is on. */
    public static function mount(string $path): string
    {
        while (! is_dir($path)) {
            $path = dirname($path);
        }

        return trim(Shell::run(['findmnt', '-n', '-o', 'TARGET', '--target', $path]));
    }

    public static function size(int|float $bytes): string
    {
        return $bytes >= 1024 ** 4 ? round($bytes / 1024 ** 4, 1).' TB' : round($bytes / 1024 ** 3).' GB';
    }
}
