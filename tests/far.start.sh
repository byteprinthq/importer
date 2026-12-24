#!/bin/sh
# Inside the far host: a server as other places leave it, then SFTP and FTP. WORD: the password, MODE: far (FTP with TLS) or plain (without).
echo "somebody:$WORD" | chpasswd 2>/dev/null
cd /home/somebody/old && mkdir -p world/region world_nether plugins/Essentials logs broken ../whole/.trash ../whole/.worlds
printf '#Minecraft server properties\nmotd=Survival with friends\nserver-ip=203.0.113.7\nserver-port=25999\nquery.port=25999\nenable-rcon=true\nrcon.port=25575\nmax-players=40\n' > server.properties
echo 'eula=true' > eula.txt
echo jar > paper-1.21.4.jar; echo jar > plugins/Essentials.jar; echo 'address: 203.0.113.7:25999' > plugins/Essentials/config.yml
dd if=/dev/urandom of=world/region/r.0.0.mca bs=1M count=40 2>/dev/null; dd if=/dev/urandom of=world/region/r.0.1.mca bs=1M count=20 2>/dev/null
for i in $(seq 300); do echo "$i" > "world/$i.dat"; done
echo spaces > 'a name with spaces.txt'; echo x > logs/latest.log; ln -s /etc way
echo a > ../whole/a.txt; echo b > ../whole/.trash/b.txt; echo c > ../whole/.hiddenfile; echo closed > broken/closed.txt; echo open > broken/open.txt
# For big.php: a crowded folder, names that are a file on one side and a folder on the other, links of every kind.
cd .. && mkdir -p many clash/stuff links/real && (cd many && seq 20000 | while read -r i; do echo "$i" > "player-$i.dat"; done; echo 'server-port=25999' > server.properties)
echo far > clash/thing; echo far > clash/stuff/inner.txt; echo fine > clash/fine.txt
(cd links && echo fine > real/fine.txt && ln -s real/fine.txt file && ln -s real folder && ln -s /etc outside && ln -s nowhere dead && ln -s . round)
sed -i 's/^write_enable=.*/write_enable=YES/; /ssl_tlsv/d' /etc/vsftpd/vsftpd.conf
[ "$MODE" = plain ] && sed -i 's/ssl_enable=YES/ssl_enable=NO/' /etc/vsftpd/vsftpd.conf
chown -R somebody:somebody /home/somebody
vsftpd /etc/vsftpd/vsftpd.conf &
exec /usr/sbin/sshd -De
