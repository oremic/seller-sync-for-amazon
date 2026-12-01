# Seller Sync for Amazon

Plugin WordPress/WooCommerce per chi vende **sia sul proprio sito sia su Amazon** (Seller Central) e vuole tenere allineati prezzi, quantità e schede prodotto senza copiare tutto a mano.

Pensato per hosting condivisi con risorse limitate: niente chiamate ad Amazon a ogni pagina, tutto lavora a blocchi in background.

*[English below](#english)*

---

## Cosa fa

| Funzione | Descrizione |
|---|---|
| **Prezzi** | Confronta i prezzi Amazon con quelli WooCommerce. Per ogni prodotto scegli chi comanda: **Amazon → sito** (predefinito) o **sito → Amazon**. Ricarico/sconto % opzionale. |
| **Quantità** | Le quantità Amazon aggiornano il sito: quantità esatta per le offerte spedite dal venditore, solo "disponibile/esaurito" per FBA o offerte inattive. |
| **Ordini del sito → Amazon** | Quando arriva un ordine sul sito, la stessa quantità viene tolta subito anche su Amazon (partendo dal valore attuale di Amazon), e rimessa se l'ordine viene annullato. Evita di vendere due volte l'ultimo pezzo. |
| **Scorte: "finisce tra X giorni"** | Pezzi venduti negli ultimi 30 giorni su sito + Amazon, ritmo giornaliero e giorni di scorta rimasti (anche per FBA). Classifica dei più venduti. |
| **Buy Box e altri venditori** | Controlla ogni giorno chi vince la Buy Box sui tuoi ASIN e se altri venditori si sono agganciati alle tue schede. |
| **Guadagno per canale** | Commissioni Amazon stimate per ogni prodotto, netto Amazon contro netto sito e "prezzo sito a pari guadagno": il prezzo più basso a cui vendere sul sito guadagnando come su Amazon. |
| **Utile vero** | Costi di acquisto senza IVA, per SKU oppure come **composizione di articoli base** (`2x T40X30 + 1x PINZA`): kit e confezioni usano i costi dei singoli. Utile e margine senza IVA su Amazon e sul sito (tolti anche corriere e imballaggio per pacco, o l'invio ai magazzini per FBA; valori medi o articoli `SPED…`/`IMB…` nella composizione), utile degli ultimi 30 giorni, avviso per i prodotti in perdita. Il filtro `ssfa_composizione_proposta` può proporre le composizioni leggendo il titolo. |
| **Prezzo da margine** | Nella tabella del guadagno scrivi un prezzo (`46,90`) o il margine voluto (`45%`): il plugin calcola il prezzo con le commissioni vere di Amazon, mostra utile e margine, e con «Applica su Amazon» lo invia (il sito segue se per quel prodotto comanda Amazon). Lo stesso per il **prezzo del sito**: se comanda Amazon, il prezzo viene «fissato a mano» e la sincronizzazione non lo sovrascrive (scorte e ordini restano collegati; si toglie nella scheda prodotto). |
| **Quantità a mano** | Nella scheda Controlli scrivi la quantità e premi «Aggiorna»: cambia subito su Amazon (offerte spedite da te) e sul sito, senza aprire i prodotti uno per uno. |
| **Problemi delle schede** | Errori che Amazon segnala sulle tue offerte attive, raggruppati per tipo con spiegazione in parole semplici. Titoli con parole ripetute correggibili con un clic (verifica di Amazon prima dell'invio). Ogni tipo di errore si può ignorare. |
| **Filtri** | Nella scheda Controlli: per canale (spediti da te / FBA) e per categoria del sito; scorte divise tra venditore e FBA. |
| **Email di avviso** | I controlli girano ogni mattina; ricevi un'email solo quando c'è qualcosa di nuovo (scorta in esaurimento, Buy Box persa, nuovo venditore, nuovo errore). |
| **Collegamento per SKU** | Il prodotto WooCommerce e l'offerta Amazon sono collegati dallo stesso SKU. Pulsanti **Collega / Scollega** e filtri (SKU o nome, attivi, disponibili, gestiti dal venditore o da Amazon). |
| **Protezione pezzi** | Se il titolo Amazon e quello del sito indicano un numero di pezzi diverso ("2 pezzi" contro "1 pezzo"), il prodotto non viene aggiornato e compare un avviso. |
| **Crea sul sito** | Da un'offerta Amazon crea una bozza WooCommerce con titolo, descrizione, punti elenco, fino a 6 immagini, prezzo, SKU ed EAN. |
| **Crea su Amazon** | Da un prodotto del sito crea l'offerta su Amazon: se l'EAN è già nel catalogo aggiunge solo l'offerta, altrimenti crea una scheda nuova copiando i dati tecnici da una tua scheda simile. Pulsante **Verifica** (controllo di Amazon, non pubblica nulla) prima di **Pubblica**. |
| **Contenuti A+** | Genera un A+ per ogni prodotto con le foto del sito impaginate alle misure Amazon, testi e tabella di confronto cliccabile tra i tuoi prodotti. **Confronto con l'A+ già approvato** (testi e foto): mostra le differenze e lascia inviare solo quelli cambiati. Verifica e invio in revisione, uno alla volta o tutti insieme. |
| **Spedizioni** | Ogni mattina controlla gli ordini spediti da te (Amazon e sito, ultimi 15 giorni) e legge lo stato dei pacchi dal corriere: GLS Italia (servizio clienti con sigla sede e codice cliente impostabili, oppure tracking pubblico) e SDA / Poste Italiane (tracking pubblico, oppure portale spedireonline.net con il tuo accesso: destinatario, chi ha ritirato, misure rilevate): da spedire, giacenze e problemi con il telefono della sede, in ritardo rispetto alla data promessa, consegnati. Email di riepilogo alle 7. **Archivio prove di consegna** (13 mesi): destinatario, indirizzo, firma e storico GLS, con ricerca e stampa per le contestazioni. |
| **Vendite Amazon in WooCommerce** | Gli ordini Amazon diventano ordini WooCommerce con stato «Amazon» (numero = numero Amazon, città/CAP/provincia, tracking): WooCommerce → Analisi vede sito e Amazon insieme. Incasso, commissioni e rimborsi veri dall'API finanze. Niente email, niente fatture, scorte non toccate, numerazione progressiva del sito non consumata. |
| **Ordini AMZ** | Menu a parte con gli ordini Amazon importati, separati dagli ordini del sito: schede Tutti / Diretti / FBA, filtro per periodo e ricerca, totali di venduto, commissioni e incasso netto, stato del pacco. |
| **Registro** | Ogni modifica (prezzo, quantità, creazione, A+) viene registrata. |

Per sicurezza il plugin parte in **modalità anteprima**: mostra cosa cambierebbe e applica solo quando premi "Applica" (o se attivi l'aggiornamento automatico).

## Requisiti

- WordPress 6.5+ e WooCommerce 8+ (compatibile con HPOS e con carrello/checkout a blocchi)
- PHP 8.0+ con estensione GD (per le immagini A+)
- Account **Amazon Seller Central** (testato su amazon.it) con un'**app privata SP-API** registrata nel Solution Provider Portal
- Per gli A+: marchio registrato in **Amazon Brand Registry**
- Ruoli dell'app SP-API: Listing prodotti, Prezzi, Inventario e monitoraggio ordini, Amazon Fulfillment (per FBA), Contenuti A+ del marchio

## Installazione

1. Scarica lo ZIP del repository (Code → Download ZIP) e caricalo da **Plugin → Aggiungi nuovo → Carica plugin**, oppure copia la cartella in `wp-content/plugins/seller-sync-for-amazon/`.
2. Attiva il plugin. Il menu è in **WooCommerce → Amazon Sync**.
3. In **Impostazioni** inserisci *Client ID*, *Client Secret* e *Refresh Token* della tua app SP-API e il tuo *Seller ID*, poi premi **Prova connessione**.
4. Premi **Aggiorna da Amazon**: il plugin scarica l'elenco delle tue offerte (report di Amazon, di solito 1–15 minuti).

Le credenziali restano nel database del tuo sito e vengono usate solo per parlare con l'API di Amazon.

## Personalizzare per il proprio negozio

Il plugin funziona così com'è con dati generici (descrizione breve, punti elenco `<li>`, dimensioni e peso di WooCommerce). Testi A+, immagini della tua libreria A+, categorie e regole specifiche si aggiungono con **filtri WordPress** in un piccolo file tuo (ad esempio un mu-plugin), senza toccare il plugin: così gli aggiornamenti non cancellano le tue modifiche.

Un esempio completo è in [`examples/profilo-esempio.php`](examples/profilo-esempio.php).

| Filtro | A cosa serve |
|---|---|
| `ssfa_gruppo` | Gruppo di un prodotto (es. materiale): il modello per "Crea su Amazon" e la tabella di confronto A+ restano nello stesso gruppo |
| `ssfa_import_categorie` | Categorie WooCommerce da assegnare con "Crea sul sito" |
| `ssfa_prefisso_sku` | Prefisso degli SKU proposti con "Crea su Amazon" (predefinito `SITO_`) |
| `ssfa_dati_base` | Marca, produttore, materiale, paese di origine proposti |
| `ssfa_punti_elenco` | Punti elenco proposti quando il prodotto del sito non ne ha |
| `ssfa_tracking_ordine` / `ssfa_tracking_supportato` | Tracking di un ordine del sito (se non usi Advanced Shipment Tracking) e corrieri da controllare |
| `ssfa_foto_principale` | Foto proposta come principale su Amazon in «Crea su Amazon» (deve essere senza scritte né loghi) |
| `ssfa_aplus_idoneo` | Quali prodotti ricevono l'A+ |
| `ssfa_aplus_info` | Dati extra del prodotto da usare nei testi A+ |
| `ssfa_aplus_testi` | Tutti i testi e le immagini dell'A+ |
| `ssfa_aplus_righe` / `ssfa_aplus_valori` | Righe e valori della tabella di confronto |
| `ssfa_aplus_chiave_confronto` | Come scegliere i prodotti "simili" per la tabella |
| `ssfa_aplus_locale` | Lingua del documento A+ (predefinito `it-IT`) |
| `ssfa_composizione_proposta` | Composizione in articoli base proposta per uno SKU partendo dal titolo |
| `ssfa_monitorati` | Quali SKU/ASIN controllare per Buy Box ed errori nelle email (predefinito: quelli presenti anche sul sito) |

## Come lavora (in breve)

- Elenco offerte: report `GET_MERCHANT_LISTINGS_ALL_DATA` (una sola richiesta per tutto il catalogo), controllato da WP-Cron ogni 5 minuti finché è pronto.
- Scritture su Amazon: Listings Items API (`patch` del prezzo, `put` per le schede nuove, con `VALIDATION_PREVIEW` prima di pubblicare).
- A+: A+ Content API e Uploads API (ogni immagine viene caricata una volta sola e memorizzata).
- Controlli giornalieri: report ordini `GET_FLAT_FILE_ALL_ORDERS_DATA_BY_ORDER_DATE_GENERAL`, FBA Inventory API, Product Pricing API (`itemOffers` a gruppi di 20), Product Fees API (a gruppi di 20), Listings Items API (`issues`). Un passo per volta, rispettando i limiti di Amazon.
- Autenticazione: solo token LWA, niente firma AWS.

## Limiti noti

- Interfaccia in italiano; testato su amazon.it (marketplace ed endpoint EU modificabili nelle impostazioni).
- Prodotti semplici WooCommerce; le varianti non sono gestite.
- Le offerte FBA non hanno quantità esatte sul sito (solo disponibile/esaurito).

## Licenza

GPL-2.0-or-later, vedi [LICENSE](LICENSE). Software fornito così com'è, senza garanzie: prova sempre prima in modalità anteprima. Amazon e Seller Central sono marchi di Amazon.com, Inc.; questo progetto non è affiliato ad Amazon.

---

## English

**Seller Sync for Amazon** is a lightweight WordPress/WooCommerce plugin for merchants selling both on their own store and on Amazon (Seller Central, SP-API private app).

- **Prices**: per-product priority (Amazon → store by default, or store → Amazon), optional % markup, preview before applying.
- **Stock**: Amazon quantities update WooCommerce (exact quantity for merchant-fulfilled offers, in/out of stock for FBA); store orders immediately decrement the Amazon quantity (and restore it on cancellation) to prevent overselling.
- **Price from margin**: type a price or a target margin (`45%`) for Amazon (real fees) or for the store, then apply it in one click.
- **Real profit**: enter purchase costs per SKU to see profit and margin per channel, 30-day profit and loss-making products; fix repeated words in titles in one click; filter by channel (FBM/FBA) and store category.
- **Daily checks with email alerts**: days of stock left based on 30-day sales (store + Amazon), best sellers, Buy Box and hijacker detection, Amazon fees and net profit per channel (with the lowest store price that matches Amazon's net), listing errors. Emails only when something new comes up.
- **SKU linking** with filters, link/unlink buttons and a guard against mismatched pack sizes.
- **Create on store** from an Amazon offer (title, description, bullets, up to 6 images, price, SKU, EAN).
- **Create on Amazon** from a store product (offer only if the EAN already exists, otherwise a new listing based on one of your similar listings), with Amazon's validation preview before publishing.
- **A+ content generator** (Brand Registry required): store photos resized to Amazon sizes, texts and a clickable comparison table; validate and submit one by one or in bulk.

Built for shared hosting with tight limits: bulk reports and background cron batches, no Amazon calls on page views. The UI is in Italian. Store-specific texts and rules are added through WordPress filters (see the table above and `examples/profilo-esempio.php`). License: GPL-2.0-or-later. Not affiliated with Amazon.
