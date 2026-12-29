<?php

// Which drives the installer suggests for files: php tests/storage.php
declare(strict_types=1);
require __DIR__.'/../src/Storage.php';

use PlainShow\Install\Storage;

$failed = 0;
$gb = 1024 ** 3;
$mount = fn (string $target, string $source, string $type = 'ext4', int $free = 500, string $options = 'rw,relatime') => ['target' => $target, 'source' => $source, 'fstype' => $type, 'options' => $options, 'avail' => $free * $gb, 'size' => 2 * $free * $gb];
$disks = fn (string $source) => match (true) {
    str_starts_with($source, '/dev/mmcblk0') => ['mmcblk0'],
    str_starts_with($source, '/dev/mapper/raid') => ['sdb', 'sdc'],
    str_starts_with($source, '/dev/sd') => [substr($source, 5, 3)],
    str_starts_with($source, 'tank') => ['tank'],
    default => [],
};
$root = $mount('/', '/dev/mmcblk0p2', free: 20);
$check = function (string $what, array $mounts, array $expected, ?array $fstab = null) use (&$failed, $disks, $root) {
    $found = array_column(Storage::choose([$root, ...$mounts], $fstab ?? array_column($mounts, 'target'), $disks), 'path');
    $ok = $found === $expected;
    $failed += $ok ? 0 : 1;
    echo $ok ? 'ok   ' : 'FAIL ', $what, $ok ? '' : ': '.json_encode($found), "\n";
};
$check('a mounted data drive', [$mount('/mnt/cloud', '/dev/sda1')], ['/mnt/cloud']);
$check('the most free space first', [$mount('/mnt/a', '/dev/sda1', free: 100), $mount('/data', '/dev/sdb1', free: 900)], ['/data', '/mnt/a']);
$check('RAID and LVM', [$mount('/srv/files', '/dev/mapper/raid-files')], ['/srv/files']);
$check('a ZFS pool needs no fstab line', [$mount('/tank/files', 'tank/files', 'zfs')], ['/tank/files'], []);
$check('another partition of the system disk', [$mount('/mnt/part', '/dev/mmcblk0p3')], []);
$check('a drive that is gone after a restart', [$mount('/mnt/usb', '/dev/sda1')], [], []);
$check('a stick in a desktop session', [$mount('/run/media/me/STICK', '/dev/sda1'), $mount('/media/me/STICK', '/dev/sdb1')], []);
$check('a drive named under /media', [$mount('/media/disk', '/dev/sda1')], ['/media/disk']);
$check('file systems without owners', [$mount('/mnt/win', '/dev/sda1', 'ntfs3'), $mount('/mnt/fat', '/dev/sdb1', 'exfat')], []);
$check('read-only and small drives', [$mount('/mnt/ro', '/dev/sda1', options: 'ro'), $mount('/mnt/small', '/dev/sdb1', free: 8)], []);
$check('homes on a drive of their own', [$mount('/home', '/dev/sda1')], []);
$check('one drive mounted twice', [$mount('/mnt/disk/inner', '/dev/sda1[/@inner]', 'btrfs'), $mount('/mnt/disk', '/dev/sda1[/@]', 'btrfs')], ['/mnt/disk']);
exit($failed ? 1 : 0);
