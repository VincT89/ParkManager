# ParkManager

Gestionale per parcheggi sviluppato con Laravel, Blade, Tailwind CSS e Alpine.js. Usa un unico database con dati e accessi separati per gestione; ogni utente lavora su un parcheggio alla volta.

Documentazione di riferimento:

- [Doppia gestione: accessi, migrazione e configurazione](docs/doppia-gestione.md)
- [Audit frontend del 28 settembre 2026](docs/audit-frontend.md)

## Gestione di più parcheggi

Una **gestione** rappresenta il confine degli accessi e delle configurazioni. Può contenere uno o più parcheggi. L'account di una persona è unico, mentre appartenenza e ruolo vengono assegnati per ciascuna gestione.

Il database e le tabelle rimangono gli stessi: non vengono creati database o prefissi diversi per ogni parcheggio. Dashboard, prenotazioni, movimenti, disponibilità, pagamenti, calendario, analisi ed esportazioni seguono il parcheggio selezionato.

### Accessi e cambio parcheggio

Esempio con A e B appartenenti a **due gestioni separate**:

| Account | Accesso assegnato | Parcheggi visibili | Selettore in alto |
| --- | --- | --- | --- |
| Cliente che amministra entrambe le gestioni | Amministratore in A e in B | A e B | Presente |
| Socio del secondo parcheggio | Amministratore solo in B | Solo B | Assente |
| Operatore del primo parcheggio | Operatore solo in A | Solo A | Assente |

Chi ha più parcheggi accessibili li seleziona dal campo **Parcheggio attivo** e conferma con **Cambia**. Chi ha accesso a un solo parcheggio vede soltanto il suo nome.

Il ruolo Amministratore vale nella gestione assegnata. Non concede accesso alle altre gestioni, neppure tramite URL o identificativi inseriti direttamente. Anche l'accesso del cliente a entrambe le gestioni deve risultare dalle sue appartenenze: non si estende automaticamente agli altri utenti di A.

Se il parcheggio viene cambiato in un'altra scheda del browser, le modifiche inviate dalla vecchia scheda vengono rifiutate con risposta `409`. Occorre ricaricare la pagina prima di salvare.

### Creare il secondo parcheggio e abilitare il socio

1. Da **Parcheggi**, aprire **Nuovo parcheggio**.
2. Lasciare selezionato **Crea una gestione con accessi separati** e inserire nome, gestione e capienza reali. Chi crea il parcheggio riceve automaticamente il ruolo Amministratore nella nuova gestione.
3. Configurare categorie, posti e tariffe del nuovo parcheggio.
4. Con B selezionato, aprire **Utenti** e aggiungere il socio con ruolo **Amministratore**. Per un nuovo account sono richieste password e conferma; la password deve avere almeno 12 caratteri.
5. Configurare le piattaforme e il relativo codice del parcheggio, quindi verificare il collegamento con ciascun fornitore.

Creare B nella gestione di A ne condividerebbe gli utenti. Per mantenere il socio separato dai dati di A, usare due gestioni distinte e assegnarlo soltanto a B.

Per aggiungere a una gestione un account già esistente, usare la stessa email e lasciare vuote le password: nome e password dell'account rimangono invariati. L'operazione deve essere eseguita da un amministratore che gestisce già l'accesso di quell'account. Il ruolo può essere diverso nelle due gestioni.

### Ruoli e registro attività

- **Amministratore** (`admin`): operatività, Analisi, configurazione dei parcheggi, categorie e tariffe, piattaforme, associazioni delle categorie, utenti e registro attività della gestione.
- **Operatore** (`staff`): prenotazioni e operazioni quotidiane, calendario e consultazione dei dati consentiti del parcheggio attivo.

La pagina **Analisi** è riservata agli amministratori della gestione selezionata. Per gli operatori la voce è nascosta nel menu su desktop e smartphone e l’accesso diretto restituisce `403`, anche usando i filtri mensili. Il permesso segue il ruolo della gestione corrente, anche per utenti con ruoli diversi in più gestioni.

La registrazione pubblica degli utenti del gestionale è disabilitata. Gli accessi si assegnano da **Utenti**; la rimozione riguarda la sola gestione corrente. Non è possibile rimuovere o declassare l'ultimo amministratore di una gestione.

Il menu di amministrazione contiene **Piattaforme, Parcheggi, Utenti, Registro attività**. Il registro conserva autore, operazione, elemento e nomi dei campi modificati; non ricostruisce i valori precedenti né le operazioni anteriori alla migrazione.

## Funzioni operative

- Creazione e modifica delle prenotazioni, ricerca, filtri ed esportazione Excel.
- Registrazione di ingressi e uscite e incassi in struttura.
- Calendario giornaliero, settimanale e mensile; elenchi delle entrate e delle uscite.
- Dashboard, analisi, avvisi e blocchi di disponibilità del parcheggio attivo.
- Categorie di sosta con codice, capienza, tariffa e stato di attivazione.
- Posti riservati ad altri usi e controllo della disponibilità prima del salvataggio.
- Prenotazioni pubbliche tramite un collegamento dedicato al parcheggio.
- Interfaccia adattata a desktop e smartphone, con scorrimento interno delle tabelle più larghe.

Le correzioni manuali a nominativo, email, telefono, targa, riferimento volo, numero di persone e note hanno precedenza sugli aggiornamenti successivi delle piattaforme. Il gestionale protegge soltanto i campi effettivamente modificati, anche quando vengono svuotati. Gli altri dati continuano a essere aggiornati dalla piattaforma, comprese le cancellazioni della prenotazione.

La modifica dei dati anagrafici può essere salvata anche quando la disponibilità è insufficiente. Cambiamenti a categoria, date o posti di una prenotazione attiva e riattivazioni richiedono la verifica della disponibilità. Questa correzione richiede la migrazione `2026_11_07_000001_add_manually_edited_fields_to_reservations`. Le correzioni già sovrascritte prima dell'aggiornamento devono essere reinserite e salvate.

### Prolungamenti e sincronizzazione dei portali

Per Parkos, ParkingMyCar e Vologio/Roosh, la migrazione `2026_12_05_000001_add_portal_stay_to_reservations` consente di conservare gli ultimi dati della sosta ricevuti dal portale. Da quel momento, quando si salvano modifiche ad arrivo, partenza o prezzo, le sincronizzazioni rispettano i singoli campi corretti. Se una nuova data del portale renderebbe la partenza precedente o uguale all'arrivo corretto, il gestionale conserva il periodo valido. Il pulsante **Ripristina dati portale** mostra le ultime date e il prezzo prima della conferma. Il ripristino ricontrolla i posti disponibili e mantiene le correzioni anagrafiche.

Quando la durata aumenta, il gestionale calcola il supplemento dalla differenza fra i costi della nuova e della vecchia durata, usando per entrambe la tariffa corrente della categoria selezionata e il numero di posti del modulo. Si contano i giorni di calendario, incluse le date di arrivo e partenza. Minimo e massimo si applicano alla sosta per posto. La differenza si aggiunge al totale salvato, senza ricalcolare gli extra o perdere sconti già applicati. Se cambiano anche posti o categoria, verificare manualmente il prezzo dei giorni già prenotati.

Premere **Usa** per riportare la proposta nel campo prezzo oppure digitare il totale concordato. **Salva modifiche** conferma l'importo nel gestionale. Se il portale non ha comunicato un totale, appare solo il supplemento. La modifica non invia addebiti o variazioni al portale.

### Regole tariffarie della sosta

Da **Parcheggi > Modifica > Categorie e tariffe**, il pulsante **Modifica** accanto al prezzo apre le impostazioni della sola categoria scelta. Le altre impostazioni tariffarie rimangono chiuse. L’amministratore sceglie **Uguale ogni giorno** oppure **Cambia dopo alcuni giorni** e conferma con **Salva modifiche**; **Chiudi** torna alla tabella. Per la tariffa variabile basta inserire prezzo iniziale, per quanti giorni vale e prezzo dei giorni successivi. La sezione facoltativa **Altri periodi di prezzo** permette di aggiungere periodi intermedi. Gli intervalli vengono ricavati automaticamente: partono dal giorno 1, sono consecutivi e l’ultimo vale per tutti i giorni successivi. Ad esempio, primi 2 giorni a 15 euro al giorno e giorni successivi a 5 euro producono 15, 30, 35, 40 e 55 euro rispettivamente per 1, 2, 3, 4 e 7 giorni. I limiti minimo e massimo si aprono dalla sezione facoltativa **Limiti di prezzo** e rimangono visibili quando sono impostati.

I giorni sono quelli di calendario, includendo arrivo e partenza. I campi facoltativi **Minimo sosta** e **Massimo sosta** limitano il costo della sosta di ciascun posto auto dopo il calcolo dei giorni. Il risultato viene moltiplicato per i posti prenotati; lavaggio e Car valet si aggiungono una sola volta per prenotazione. Con minimo 20 euro, massimo 45 euro e le fasce dell’esempio, un posto costa 20 euro per un giorno e 45 euro per sette giorni; due posti per sette giorni costano 90 euro prima dei supplementi. Lasciare un limite vuoto lo disattiva; zero è un importo valido. Il massimo deve essere almeno uguale al minimo.

Il sito mostra le regole della categoria in linguaggio semplice e calcola il preventivo sul server, con sosta, lavaggio, Car valet e totale distinti. Le nuove prenotazioni conservano nel riepilogo anche la spiegazione della tariffa applicata e l’importo della sosta. Modificare le tariffe vale per le nuove prenotazioni: prenotazioni esistenti, pagamenti già predisposti e importi ricevuti dalle piattaforme conservano il prezzo salvato. Se il totale viene poi modificato manualmente, il riepilogo omette la spiegazione del vecchio preventivo. Gli aggiornamenti delle categorie che omettono le nuove impostazioni le conservano. La migrazione `2026_12_04_000001_add_pricing_rules_to_parking_products` mantiene le categorie esistenti in modalità fissa, con gli importi originari e i limiti disattivati. Eseguirla insieme alla pubblicazione del codice; configurare e attivare le fasce dal gestionale dopo l’aggiornamento.

### Lavaggio facoltativo

Il modulo pubblico permette di aggiungere lavaggio interno, esterno oppure interno + esterno. Un amministratore può impostare i tre prezzi per ciascun parcheggio da **Parcheggi > Modifica > Prezzi del lavaggio**, confermando con **Salva dati del parcheggio**. I prezzi iniziali concordati sono rispettivamente 10, 10 e 20 euro; la tariffa combinata è indipendente dalla somma delle altre due. Il supplemento si applica una sola volta per prenotazione ed è cumulabile con Car valet. Il server legge i prezzi del parcheggio e ricalcola il totale al salvataggio, conservando il tipo e il supplemento applicato in `car_wash` e `car_wash_surcharge`. Le modifiche successive ai prezzi valgono per le nuove prenotazioni; quelle già registrate conservano supplemento, totale e importi da pagare originali.

Il riepilogo di pagamento e la conferma mostrano il lavaggio incluso nel totale. Nel gestionale la scelta compare nel dettaglio, nella tabella Prenotazioni e nelle Uscite del calendario e della dashboard. Il filtro **Con lavaggio** conserva gli altri filtri e la paginazione e si applica anche all’esportazione Excel, che include la colonna Lavaggio.

L’aggiornamento richiede la migrazione `2026_11_25_000001_add_car_wash_to_reservations`. La migrazione inizializza le prenotazioni esistenti con lavaggio assente e supplemento pari a zero.

La configurazione per parcheggio richiede anche `2026_11_26_000001_add_car_wash_prices_to_parkings`, che inizializza i tre prezzi a 10, 10 e 20 euro e conserva i dati delle prenotazioni esistenti. Sono ammessi importi da 0 a 99.999.999,99 euro con al massimo due decimali.

### Lavaggi nelle prenotazioni importate

La sincronizzazione cerca il lavaggio negli extra di Parkos (`products`), ParkingMyCar (`add_services`) e Vologio/Roosh (`options`). La descrizione del servizio determina il tipo. Se manca il tipo, le tabelle mostrano solo **Lavaggio** e il filtro **Con lavaggio** include la prenotazione. Solo nel dettaglio compare la nota «Tipologia non indicata dal portale». Le note libere del cliente vengono ignorate. Un elenco di extra assente o illeggibile conserva la scelta precedente, un elenco esplicitamente vuoto la rimuove. Il prezzo indicato per il lavaggio è informativo e non viene aggiunto al totale del portale.

Per recuperare i lavaggi già presenti nei dati originali, sostituire `ID_PARCHEGGIO` con l'identificativo del parcheggio ed eseguire prima la simulazione. Il secondo comando aggiorna solo le prenotazioni senza lavaggio e senza supplemento. Entrambi lavorano sui dati salvati, senza contattare i portali.

```sh
php artisan reservations:backfill-car-wash ID_PARCHEGGIO --dry-run
php artisan reservations:backfill-car-wash ID_PARCHEGGIO
```

### Filtro delle prenotazioni valet

In **Prenotazioni**, selezionare **Solo valet** per vedere le prenotazioni riconosciute come valet. Il filtro si combina con canale, stato, ricerca e date; resta attivo nella paginazione e nell'esportazione Excel. Disattivandolo tornano visibili anche le prenotazioni ordinarie e quelle con servizio non identificato, sempre nel parcheggio selezionato.

Il modulo pubblico del sito e l'inserimento manuale permettono di scegliere **Parcheggio standard** oppure **Car valet**, con Parcheggio standard preselezionato. La scelta compare nel riepilogo pubblico e nel dettaglio della prenotazione ed è modificabile dal gestionale. Indica soltanto il servizio: non cambia prezzi, posti occupati o regole di disponibilità. In modifica, **Non specificato** conserva lo stato delle vecchie prenotazioni prive di classificazione. Per le prenotazioni importate, una successiva sincronizzazione aggiorna il servizio secondo i dati della piattaforma.

Il servizio è salvato in `reservations.is_valet`: `true` indica valet, `false` un servizio ordinario riconosciuto, `null` un valore mancante o non riconosciuto. Parkos documenta `parking_type` con valori `shuttle` o `valet`. La [documentazione ParkingMyCar](https://documenter.getpostman.com/view/15764785/TzRX9ReF) usa `carvalet: "Parcheggio + Car Valet"` per il valet e `carvalet: "Parcheggio"` per il servizio ordinario; sono riconosciute anche le etichette esplicite `Valet` e `Car Valet`. Per Roosh il riconoscimento associa `service_id` al catalogo delle sedi. Non ricava il servizio da note, nomi dei clienti o categorie coperto/scoperto. Le modifiche agli altri campi conservano la classificazione; una successiva risposta API non riconoscibile la riporta a `null`.

La migrazione `2026_10_26_000001_add_is_valet_to_reservations` recupera i dati riconoscibili dai JSON Parkos/ParkingMyCar già salvati, senza chiamare API. Per riclassificare lo storico ancora sconosciuto di un singolo parcheggio, incluso Roosh, sostituire `ID_PARCHEGGIO` con l'ID reale e verificare prima la simulazione:

```bash
php artisan reservations:backfill-valet ID_PARCHEGGIO --with-catalog --dry-run
php artisan reservations:backfill-valet ID_PARCHEGGIO --with-catalog
```

Il comando non modifica prezzi, date, note o classificazioni già note. `--with-catalog` consulta il catalogo Roosh usando le credenziali della gestione selezionata; omettendolo vengono letti soltanto i JSON salvati.

Quando Roosh usa una sede esterna distinta per il valet, associare esplicitamente il relativo **codice servizio** a una categoria del parcheggio in **Piattaforme**. L'importazione include soltanto i servizi valet associati a quel parcheggio, anche negli import per periodo di sosta. La sola presenza nel catalogo non concede accesso ad altre sedi. Un servizio disabilitato nel catalogo può identificare prenotazioni storiche: il gestionale non lo attiva sulla piattaforma.

Le ricerche Roosh per codice servizio vengono eseguite separatamente, mantenendo la paginazione e rimuovendo i duplicati: nell'API verificata, una richiesta con più codici separati da virgole restituiva un elenco vuoto anche in presenza di prenotazioni. Il recupero per periodo di sosta include lo storico; la sincronizzazione live riguarda invece la finestra delle ultime modifiche.

## Capienza e disponibilità

| Modalità nell'interfaccia | Valore interno | Comportamento |
| --- | --- | --- |
| Posti condivisi tra le categorie | `shared` | Le categorie utilizzano la capienza fisica totale del parcheggio, rispettando anche i propri limiti. La disponibilità è il minimo fra disponibilità della categoria e disponibilità globale. |
| Posti separati per categoria | `per_product` | Ogni categoria ha disponibilità indipendente. Le allocazioni e i blocchi parziali riguardano una categoria. «Parcheggio esaurito» vale per tutte. |

La disponibilità considera prenotazioni confermate o modificate, prenotazioni in attesa non scadute e le riserve di capacità applicabili. Le categorie inattive non sono prenotabili.

Due intervalli si sovrappongono quando:

```text
inizio_esistente < fine_richiesta e fine_esistente > inizio_richiesta
```

`ReservationService` verifica nuovamente la disponibilità dentro una transazione. Per le nuove prenotazioni online e in modalità `shared` acquisisce il lock sul parcheggio e poi sulla categoria. Per le altre operazioni in modalità `per_product` blocca la categoria.

La disattivazione delle anagrafiche, dei blocchi e delle allocazioni usa `is_active`. Le prenotazioni hanno invece un proprio `status`: non usano `is_active` per determinarne lo stato.

### Blocchi del sito di prenotazione

In **Blocchi → Nuovo blocco** indica inizio e fine. Il motivo è facoltativo e resta nel gestionale.

- **Parcheggio esaurito** impedisce nuove prenotazioni sul sito per tutte le categorie, anche se la sosta si sovrappone solo in parte al blocco. Non serve indicare la capienza.
- **Blocco parziale** sottrae i posti indicati dalla capienza condivisa o dalla categoria selezionata. I blocchi parziali si sommano solo quando sono contemporanei. Restano validi i limiti ordinari di capienza.

Il sito verifica il periodo al preventivo e al salvataggio. Una sosta può terminare all’inizio di un blocco o iniziare alla sua fine. Il comando **Rimuovi** disattiva il blocco prima della scadenza.

I nuovi blocchi riguardano solo il sito. Le prenotazioni già registrate, comprese quelle in attesa di pagamento entro la scadenza, e le importazioni dai portali mantengono le regole esistenti. Per fermare le vendite sui portali occorre intervenire sui rispettivi canali.

I blocchi precedenti conservano la quantità e il canale impostati. Per sostituire una vecchia «Chiusura» di un solo posto, crea prima «Parcheggio esaurito» per il periodo desiderato e poi rimuovi il vecchio blocco.

## Prenotazioni pubbliche e pagamenti

Il collegamento dedicato è `/booking?parking={public_booking_key}` ed è disponibile nella configurazione del parcheggio. `/booking` continua a servire il parcheggio pubblico predefinito. Categorie, disponibilità, tariffa e prenotazione sono limitate al parcheggio individuato dal collegamento.

Le prenotazioni da sito web:

- ricevono un codice `WEB-` seguito da 32 caratteri casuali;
- nascono in stato `pending`, con scadenza impostata a 15 minuti dal flusso pubblico;
- occupano disponibilità finché sono in attesa e non scadute;
- vengono confermate attraverso il flusso di conferma della prenotazione.

Il servizio generale usa una scadenza di 30 minuti solo quando una prenotazione `pending` viene creata senza una scadenza esplicita. Il comando pianificato annulla le prenotazioni in attesa scadute.

Il canale `website` e il suo collegamento vengono predisposti quando si crea un parcheggio dal gestionale. La prenotazione pubblica richiede che il canale e il collegamento attivo esistano già; non li crea durante l'invio del cliente.

I **pagamenti in struttura** sono disponibili. La scelta pubblica del metodo e i pulsanti dei **pagamenti online** restano disabilitati: questo aggiornamento prepara Stripe senza attivare nuovi incassi sul sito. Non viene attivato il collegamento PayPal.

In **Pagamenti**, accessibile solo agli amministratori, si configura Stripe per l'intera gestione (tutti i suoi parcheggi). La pagina mostra la modalità prova/reale, la chiave pubblica e l'indirizzo delle notifiche dedicato alla gestione. Chiave segreta e segreto di firma sono salvati nell'array cifrato `managements.payment_settings`, mai riproposti nei campi o nei dati precedenti del modulo. Lasciare vuoti i campi segreti conserva i valori salvati. Il salvataggio della gestione iniziale sostituisce il ricorso alle variabili d'ambiente per i pagamenti, conservando anche gli eventuali dati PayPal. Nessun file `.env` viene modificato. La configurazione ereditata usa `STRIPE_ENABLED=false` come valore predefinito; abilitare il collegamento dal pannello dopo averlo completato.

Le chiavi devono appartenere alla stessa modalità; per cambiare account/modalità occorre inserire i dati del nuovo collegamento. Il sistema controlla formato e coerenza, **non** l'effettiva validità delle credenziali o la consegna dei webhook. Il passaggio reale richiede una prova completa con Stripe e il dominio HTTPS pubblicato. Non cambiare chiavi/segreto di firma mentre ci sono pagamenti Stripe in attesa; è invece possibile disabilitare i nuovi tentativi mantenendo la ricezione delle conferme di quelli già avviati.

Eventi Stripe da configurare sull'indirizzo mostrato: `checkout.session.completed`, `checkout.session.async_payment_succeeded`, `checkout.session.async_payment_failed`, `checkout.session.expired`, `payment_intent.succeeded`. Sono mantenuti anche gli endpoint precedenti della gestione iniziale. Il segreto di firma dell'endpoint deve corrispondere alla modalità e all'account delle chiavi; il segreto del comando Stripe CLI locale è distinto da quello dell'endpoint pubblicato.

L'avvio Stripe usa il prezzo già salvato, inclusi sosta, lavaggio e valet, con addebito in EUR e metodi carta. Prima di chiamare Stripe salva il tentativo e i parametri, riutilizzati con la stessa chiave di idempotenza dopo un timeout. Le richieste ripetute recuperano la sessione esistente e non allungano la scadenza. La sessione dura 31 minuti dall'avvio; il posto resta riservato per altri 5 minuti per ricevere la conferma. La finestra pubblica iniziale di 15 minuti e il flusso ordinario all'arrivo rimangono invariati. Durante un tentativo Stripe in corso la conferma all'arrivo viene bloccata per evitare conflitti.

Solo una sessione effettivamente pagata o un PaymentIntent riuscito confermano il pagamento, con firma, gestione, riferimenti, importo e valuta verificati. Il ritorno da Stripe verifica la sessione salvata anche se il webhook è in ritardo; una pagina di attesa controlla lo stato senza avviare altri incassi. Le notifiche ripetute non duplicano la conferma. Gli incassi su prenotazioni già scadute/annullate o con un altro pagamento vengono registrati e segnalati in **Pagamenti > Pagamenti da verificare**, limitatamente al parcheggio selezionato: non rioccupano posti e non producono rimborsi automatici. Anche importi/valute discordanti richiedono un controllo e conservano l'evidenza del motivo. Il comando delle scadenze chiude le sessioni Stripe ancora aperte prima dell'annullamento e ricontrolla la prenotazione sotto blocco; un errore temporaneo lascia il tentativo da riprovare al passaggio successivo dello scheduler.

Le prove automatiche usano database in memoria, dati artificiali e un gateway Stripe simulato. Coprono configurazione/accessi, isolamento, totale, ripetizioni, timeout, firma, sessioni non ancora pagate, ritorni e incassi tardivi. Non attestano un incasso reale né il collegamento con l'account del cliente.

La nuova gestione mostra il proprio nome e non eredita automaticamente logo, contenuti commerciali o documenti contrattuali della gestione iniziale. Per pubblicarne il servizio occorrono i contenuti reali del nuovo parcheggio.

## Inviti WhatsApp a recensire su Google

In **Parcheggi > WhatsApp e recensioni** l’amministratore configura il mittente Twilio, il modello approvato e il [link per richiedere recensioni](https://support.google.com/business/answer/16816815?hl=it) del parcheggio. Prima di attivare gli invii prepara su Twilio un [mittente WhatsApp](https://www.twilio.com/docs/whatsapp/self-sign-up), una chiave API con accesso all’invio e un [Messaging Service con Advanced Opt-Out](https://www.twilio.com/docs/messaging/tutorials/advanced-opt-out) per gestire STOP. Aggiungi il mittente al servizio e sottoponi il testo fisso riportato nella pagina come modello WhatsApp con le due variabili del testo. Inserisci il suo Content SID una volta approvato.

Lo scheduler cerca ogni minuto le prenotazioni confermate o modificate con uscita registrata da almeno 24 ore. L’invio riguarda le nuove uscite dopo l’attivazione, con un solo tentativo per prenotazione. Il consenso è facoltativo nel modulo pubblico. Per le altre prenotazioni l’operatore lo registra dal dettaglio dopo averlo ricevuto dal cliente. La revoca nel dettaglio annulla il consenso per quella prenotazione. Una modifica del numero richiede il consenso per il numero attuale. Se la risposta di Twilio è incerta, verifica il registro Twilio prima di qualsiasi invio manuale. Lo stato «Invito affidato a Twilio» indica che Twilio ha accettato il messaggio.

Prima della configurazione esegui la migrazione `2026_11_17_000001_add_whatsapp_review_invitations`. Le credenziali sono cifrate per parcheggio con la chiave dell’applicazione. Gli invii partono solo nei parcheggi in cui vengono attivati.

## Piattaforme e sincronizzazioni

Sono presenti integrazioni per **Parkos, ParkingMyCar e Vologio**. I prodotti esterni vengono associati alle categorie interne tramite `PlatformProductMapping`.

Le piattaforme sono configurate per gestione e possono usare lo stesso codice in gestioni differenti. Le credenziali dedicate sono cifrate e i token hanno cache separate. Una gestione priva di credenziali non usa automaticamente quelle di un'altra.

Per riutilizzare una connessione già esistente occorre un amministratore abilitato anche alla gestione iniziale. Va verificato con il fornitore che quell'account comprenda il nuovo parcheggio e va impostato il relativo identificativo esterno. Il socio può amministrare B senza modificare l'identità di una connessione condivisa.

Dalla pagina **Piattaforme** si possono aggiornare le prenotazioni o importare un periodo. Le attività automatiche sono definite in [routes/console.php](routes/console.php):

| Attività | Frequenza prevista |
| --- | --- |
| Sincronizzazione delle connessioni attive (`sync:automatic`) | Ogni 5 minuti |
| Annullamento delle prenotazioni in attesa scadute | Ogni minuto |
| Elaborazione della coda database fino al suo svuotamento | Ogni minuto |

Queste attività richiedono che lo scheduler Laravel sia in esecuzione. Le connessioni con fornitori reali vanno configurate e verificate nel proprio ambiente.

## Architettura

| Componente | Responsabilità |
| --- | --- |
| `Management`, `management_user` | Gestione, appartenenze e ruoli degli utenti |
| `ParkingContext`, `ParkingScope` | Contesto corrente e limitazione delle query |
| `ResolveParkingContext` | Accesso al parcheggio e controllo delle modifiche da schede obsolete |
| `ResolvePublicBookingContext` | Individuazione del parcheggio del flusso pubblico |
| `ReservationService` | Creazione e aggiornamento delle prenotazioni con verifica della disponibilità |
| `AvailabilityService`, `ParkingAssignmentService` | Disponibilità e assegnazione nel contesto del collegamento pubblico |
| `AdapterRegistry`, `PlatformConnectionFactory`, `SyncListingJob` | Integrazioni e sincronizzazioni per gestione |
| `PaymentConfiguration`, `PaymentConfirmationService` | Configurazione e conferma dei pagamenti |
| `ActivityRecorder` | Registrazione delle attività |

Per nuove operazioni interne, mantenere le rotte nel gruppo `parking.context`, includere `@parkingContext` nei moduli di modifica e usare `ParkingContext::run` nei job che elaborano un parcheggio. Le query SQL dirette richiedono filtri espliciti: l'isolamento è applicativo.

## Requisiti e avvio locale

- PHP 8.3 compatibile con `composer.json`, Composer e le estensioni richieste dalle dipendenze.
- Laravel 13, installato tramite Composer.
- Node.js compatibile con Vite 8: `^20.19.0` oppure `>=22.12.0`, e npm.
- Database configurato in `.env`; la suite automatica usa SQLite in memoria.

Per una **nuova installazione locale**, installare le dipendenze:

```sh
composer install
npm ci
```

Copiare `.env.example` in `.env` se il file non esiste e configurare URL, database, posta e integrazioni. Poi:

```sh
php artisan key:generate
php artisan migrate
npm run build
```

Generare `APP_KEY` soltanto per una nuova installazione. In un ambiente esistente va conservata, perché serve anche a decifrare le credenziali salvate.

Avviare l'ambiente di sviluppo:

```sh
composer run dev
```

Lo script avvia server Laravel, Vite, elaborazione della coda e lettura dei log. Per eseguire anche le attività pianificate in locale, usare un terminale separato:

```sh
php artisan schedule:work
```

### Dati dimostrativi

Su un database locale dedicato e sacrificabile è disponibile `php artisan db:seed`. **`DatabaseSeeder` svuota e ricrea i dati dimostrativi**: non è un comando di aggiornamento dei dati esistenti. Rifiuta ambienti diversi da `local`/`testing` e database con più gestioni, ma questi controlli non sostituiscono la scelta di un database di prova.

Gli account dimostrativi sono definiti in [UserSeeder](database/seeders/UserSeeder.php). Per le prove dei due parcheggi usare le fixture dedicate in `tests/Browser/prepare.php`.

## Aggiornamento di un ambiente esistente

La migrazione `2026_09_17_000001_create_management_boundaries` assegna dati e utenti esistenti alla gestione iniziale. Non crea automaticamente il secondo parcheggio operativo o l'account del socio.

Prima della pubblicazione, eseguire un backup e verificare la migrazione su una copia con lo stesso motore del database di destinazione. Distribuire codice e risorse compilate, applicare `php artisan migrate --force` durante la manutenzione e riavviare i worker con il codice aggiornato, conservando `APP_KEY`.

La procedura e le limitazioni del rollback sono descritte in [Doppia gestione](docs/doppia-gestione.md). L'attivazione comprende anche configurazione dei parcheggi, accessi, categorie, tariffe e collegamenti reali alle piattaforme.

## Verifiche

La suite PHP copre disponibilità, capacità, prenotazioni pubbliche, pagamenti, migrazione, ruoli, isolamento delle gestioni e sincronizzazioni.

Esecuzione in PowerShell con configurazione di test e database in memoria:

```powershell
$env:APP_ENV = 'testing'
$env:APP_CONFIG_CACHE = 'bootstrap/cache/testing_config.php'
$env:DB_CONNECTION = 'sqlite'
$env:DB_DATABASE = ':memory:'
$env:DB_URL = ''
php vendor/bin/pest --compact
```

Usare un terminale dedicato ai test: queste variabili rimangono impostate nella sessione. La compilazione delle risorse si verifica con:

```sh
npm run build
```

Le prove browser usano Chrome/Chromium con Playwright e un profilo temporaneo. Richiedono il server locale collegato al database dedicato `storage/framework/testing/management-browser.sqlite`, preparato con `tests/Browser/prepare.php`; il preparatore rifiuta database diversi o fixture già popolate. Usare le impostazioni di isolamento descritte in [Doppia gestione](docs/doppia-gestione.md).

Configurare `PLAYWRIGHT_MODULE` con il modulo Playwright disponibile nell'ambiente, `BROWSER_EXECUTABLE` con il browser di test e, se diverso da `http://127.0.0.1:8765`, `BROWSER_TEST_URL`. Dopo aver preparato e avviato l'ambiente isolato:

```sh
node tests/Browser/management.cjs
node tests/Browser/frontend.cjs
```

- `management.cjs`: cambio parcheggio, accessi del socio, utenti, pagamento in struttura e prenotazione pubblica.
- `frontend.cjs`: 21 pagine a 360, 768 e 1440 pixel, menu, dialoghi, calendario, errori di salvataggio e cambio parcheggio in un'altra scheda. `FRONTEND_AUDIT_PAGES` consente di limitare le pagine e aggiunge la verifica a 1920 pixel.

Nella verifica del **28 settembre 2026** sono passati **174 test PHP con 532 asserzioni**, la compilazione e le prove browser descritte nell'[audit frontend](docs/audit-frontend.md). Questi risultati riguardano l'ambiente di prova; le integrazioni con i fornitori reali richiedono una verifica dedicata.
