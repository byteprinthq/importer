# Importer

Move a server here from another host in a few minutes. The files go straight from there to here, not over your computer.

Made by [Zrzur](https://zrzur.com), part of [Byteprint](https://github.com/byteprinthq): extensions and a new look for Pterodactyl v2.

![Picking what to bring](art/page.webp)

## What you get

One card asks one thing at a time: where the files are, how to sign in, what to bring, what happens here. Then it runs, also when the browser is closed.

- **From** another Pterodactyl or Pelican panel, SFTP, FTP and FTPS, an archive (zip, tar, tar.gz) by its address, or git.
- **Another panel**: with its address and your client API key it shows your servers there, fills in the SFTP details and remembers the startup settings. The password of
  your account there is still needed for the files. Nothing on the other side is ever changed, and the key is not stored.
- **Connection test** in plain words. The first time a machine shows its key you see and confirm it; if it is another one later, you are warned.
- **Look around** on the other side and tick folders and files, also in different folders.
- **Here**: files that exist are replaced, kept, or the newer one wins. If you like, the server is stopped, a backup is made and everything is emptied first.
- **While it runs**: files, size, speed, time left. Stop it and go on later; what has arrived is not fetched again.
- **Afterwards** both sides are compared by number and size. You see what was left out and why, and get a mail if it took longer than a minute. With the extension Zrzur Bot
  people can have it in Zrzur instead, and the administrator can send it to a channel: done, did not work, or waiting for the person. Only the name of this server is told, never where
  the files came from.
- **What is left to do**: lines in `server.properties`, proxy and plugin settings that still name the old host, each with a proposal; startup settings that were
  different there; and the start file, if it has another name here.
- **Only compare**, and **bring what is new** for a last time right before you move.

Seven languages: English, Arabic, German, French, Spanish, Russian, Chinese. The panel takes the entry in the menu ("Importer") from the package, so that stays English.

## Every feature in pictures

### Say where the files are now

Another Pterodactyl or Pelican panel, SFTP, FTP, an archive from an address, or Git.

![The connection by SFTP: host, port, user name and password](art/sftp.webp)

For another panel, give its address and an API key of yours there.

![The connection to another panel](art/panel.webp)

### Check that it is the right machine

The first time, the key of the machine is shown and you say yes to it.

![The question about the key of an SFTP machine](art/key.webp)

### Pick what to bring

Tick folders and files, or nothing at all for everything.

![The list of files on the other side with four ticked](art/pick.webp)

### Say what happens here

The folder, whether to empty the server first, what wins when a file is here already, and a backup before.

![The choices for the files that are here already](art/here.webp)

### Look once more, or only compare

![The summary before the start, with the buttons to compare or to import](art/go.webp)

### Watch it go

You can close the page. The import goes on.

![A running import with its progress and speed](art/running.webp)

### See what is left to do

The result says what arrived. Lines of the old host that no longer fit are proposed with their new value, and databases are listed.

![A finished import with two lines to change and one database](art/done.webp)

### In Arabic and on a phone

<img src="art/arabic.webp" width="66%" alt="The first step of the importer in Arabic, from right to left"> <img src="art/phone.webp" width="26%" alt="The first step of the importer on a phone">

## Install

    byp install https://github.com/byteprinthq/importer

You need Pterodactyl v2 and [byp](https://github.com/byteprinthq/byteprint). Without byp: take the `.byp` file from the newest release, rename it to
`.pteroext` and upload it under Admin, Extensions. The panel's queue and its scheduler (cron) have to run, as Pterodactyl asks for anyway.

SFTP, FTP and git are work Wings cannot do. For these install the extension **Node** as well and set up its program on the machine. Without it, an archive from an
address still works through Wings, and the page says what is missing for the rest.

## Settings

Admin, Extensions, Importer.

| Setting | At first | What it does |
|---|---|---|
| Where files may come from | all five | The kinds people can choose |
| Allow FTP without encryption | off | Everybody between the two machines could read the password. If you allow it, people are warned before they type one |
| Imports at the same time on a node | 2 | The others wait in line. A server has one at most |
| Largest import on a server without a disk limit | 100 GiB | So that nobody fills the disk of the node by mistake. 0: no limit |
| People may keep places | on | With password, encrypted, only for the person who saved it |
| Hours a password is kept after an import that stopped or is not complete | 24 | So that people can go on without typing it. 0: forgotten at once |
| Mail when an import has ended | on | To the person who started it, if it took longer than a minute. What people chose in Zrzur Bot goes out all the same |
| Days in the list | 90 | How long ended imports are shown |

Addresses in private networks are refused. Only the owner of a machine can allow them: for SFTP, FTP and git with `private_networks` in the settings of the program on
the node, for another panel with `IMPORTER_PRIVATE_ORIGINS=https://panel.internal` in the environment of this panel.

## With Plans

Plans can set, for each egg: which sources may be used (another panel, SFTP, FTP, archive, git), the largest import in GB, and how many imports a server may start within 24 hours. A source switched off in the settings here stays off. Comparing only, and going on with an import that was counted within the last day, are not counted. With an archive or git the size is only known while it arrives: the import stops at the limit and what has arrived stays. Where SFTP is not allowed but another panel is, only a user name as a panel gives it (`name.1a2b3c4d`) is taken. A lowered limit applies to imports started afterwards; a running one finishes.

## Rights

The owner of a server and administrators may do everything. Subusers need `ext.importer.import` together with the panel's rights to list, create and update files.
Some things need more:

| To | Needs as well |
|---|---|
| empty the server first | delete files |
| make a backup first | create backups |
| stop the server | stop |
| bring files to a server that has never run | start |
| see and change lines in settings | read file contents |
| see and take over startup settings | read startup, update startup |

An import runs with the rights of the person who started it. If they are taken away, it stops. Stopping the server, the backup and emptying each ask for their own right
once more, right before they happen. Whoever goes on with the import of somebody else sees what is deleted and says yes to it himself. Start, end, stopping and emptying are written into the server's activity log.

## Limits

- The server has to be off while files are brought. It is not started again afterwards: look at what is left to do first.
- The folder of a server that has never run belongs to the machine, not to the server. The import then starts the server once, ends it as soon as it runs, and goes on.
  Without the right to start, it stops and says so.
- The password of the other panel cannot be replaced by the API key; that is how SFTP works there.
- Databases are only listed, not moved. The page explains what to do.
- Emptied without a backup, files go to the trash of the panel's file manager if there is one (extension Trash) and both fit on the server's disk. Otherwise they are gone.
- Links are left out, and so are files the egg hides (`file_denylist`). When a server is emptied, hidden files stay.
- Emptying deletes only the names the person was shown. What turned up later stays and is named afterwards.
- Folders of other extensions (`.trash`, `.backups-plus`, `.network`, `.rusttools`, `.worlds`, `.games`, `.market`, `.versions`, `.saves`, `.arktools`, `.cfxtools`, `.zomboidtools`, and others that are closed in the file manager) are
  no target, are not deleted, and are left behind on the other side when they lie at the top of what is brought. The result says so.
- An import is "Done" only when every file is there. Otherwise it is "Not complete", names the files (100 at most), and can try the missing ones again. What was changed here since then stays.
- The server has to stay off. If somebody starts it while files are brought, the import stops and says so.
- The check compares number and size, not the contents.
- Without the program, an archive is unpacked by a command of the panel's schedule: it begins within a minute, and is started only when an archive waits.
- A server that has never run is started for a moment so that Wings hands over its folder. What the game writes in that moment is deleted again when existing files are to be kept,
  if the person may delete files. Otherwise these few files count as "here already".
- Names that begin with a dot come over FTP only with the program of Node 1.2.0 or later. An FTP server that hides them even when it is asked for them cannot be seen through: SFTP shows them.
- Some FTP servers do not tell when a file was changed. Then "the newer one wins" keeps what is here, and going on fetches everything again.
- Archives and git cannot be compared with what is here.
- Without the program on the node, an archive replaces files of the same name, its host has to say how large it is, and unpacking cannot be stopped half way.
- Old addresses are looked for in known files and the settings of plugins, 40 files at most, each up to 512 KiB. Look over the rest yourself.

## What leaves your panel

Only what you ask for. The node connects to the host you name. For "another panel", your panel asks that one for the list of servers and the details of the one you choose;
for an archive without the program on the node, it asks the host for the size. They see the addresses of your machines. Nothing goes to us.

Passwords are stored encrypted while an import needs them, never written into logs or the activity, and never sent back to the browser. **An import that stopped or is not complete
keeps its password for up to 24 hours** (see the settings), so that people can go on. "I am done with this" forgets it at once. The startup settings the other panel told are kept for a
day at most; those that look like a secret are covered.

An archive without the program on the node is loaded by Wings. Wings 1.13.6 follows no redirects and refuses addresses in private networks itself at the moment it connects
(`router/downloader/downloader.go`); this panel looks for the last address first, and an archive that grows beyond the size its host named is stopped.

## Remove it

    byp remove importer

No file of a server is touched. History and saved places stay in the panel's database, as with every extension of the panel.
`DROP TABLE impo_imports, impo_places, impo_machines;` and `DELETE FROM migrations WHERE migration LIKE '%create_impo_tables';` remove them.

## Build it yourself

    byp dev

Tests: `tests/units.php` and `tests/panel.php`; their first lines say how to run them.

## Made by Zrzur

This is part of [Byteprint](https://github.com/byteprinthq), a volunteer project by [Zrzur](https://zrzur.com), the open-source group chat for friends and communities.
Questions and wishes: the issues here, or the [Zrzur server](https://zrzur.cc/zrzur).

## Licence

[PolyForm Perimeter 1.0.0](LICENSE). Copyright (c) 2026 [Zrzur](https://zrzur.com). In plain words (the licence itself is what counts):

- You may use it for free, also on a panel you earn money with.
- You may read the code, change it for yourself, and send changes back.
- You may not sell it, sell a changed version, or offer something in its place, not even for free.
- The notice with our name stays in every copy.
- Parts that came from others keep their own licence. They are named in the file.

The source is open to read; it is not "open source" in the sense of the Open Source Initiative, because of the third point.
