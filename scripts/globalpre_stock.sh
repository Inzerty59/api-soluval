#!/bin/bash
# flock : pas de chevauchement si un passage dépasse 2 min
# Nuit : --retry --limit=100000 retente les pièces sans référence/véhicule/année (référentiel ETAI ou Opisto mis à jour)
exec 9>/tmp/globalpre_stock.lock
flock -n 9 || exit 0
echo "$(date '+%Y-%m-%d %H:%M:%S') - Running app:globalpre:stock $*" >> /var/www/html/api-soluval/var/log/cron.log
docker exec -u www-data www-api bash -c "php bin/console app:globalpre:stock $*" >> /var/www/html/api-soluval/var/log/cron.log 2>&1
if [ $? -ne 0 ]; then
  echo "La tâche app:globalpre:stock a échoué le $(date '+%Y-%m-%d %H:%M:%S')" | mail -s "Echec cron app:globalpre:stock" dev.inzerty@groupevitaminet.com
fi
