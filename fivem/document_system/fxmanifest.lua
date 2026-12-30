fx_version 'cerulean'
game 'gta5'
lua54 'yes'
node_version '22'

name 'document_system'
description 'Wolfpack Documents ohne Webseite – das ganze System läuft im FiveM-Server'
author 'Wolfpack Gaming'
version '1.0.0'

client_script 'client/client.lua'
server_script 'server/host.js'

-- Unsichtbare Seite: erst damit dürfen die Tablet-Seiten dieser Resource Rückrufe an client.lua schicken
ui_page 'web/idle.html'
nui_callback_strict_mode 'true'

files {
    'web/idle.html',
    'web/page.html',
    'web/bridge.js',
    'web/assets/**/*',
}
