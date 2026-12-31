<?php
/* Copyright (C) 2026		Maxime DION				<m.dion@guiltek.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

/**
 * \file    dunning/class/dunning.class.php
 * \ingroup dunning
 * \brief   Engine of the reminders of unpaid customer invoices: levels, selection, sending, promises
 */

// All includes are here: the scheduled job only loads master.inc.php
require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/date.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/payments.lib.php';
require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
require_once DOL_DOCUMENT_ROOT.'/categories/class/categorie.class.php';
require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
require_once DOL_DOCUMENT_ROOT.'/comm/action/class/actioncomm.class.php';
require_once DOL_DOCUMENT_ROOT.'/cron/class/cronjob.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.formmail.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/CMailFile.class.php';


/**
 * Reminders of unpaid customer invoices by levels.
 * The agenda events linked to the invoices are the memory of the reminders sent and of the payment promises.
 */
class Dunning
{
	/**
	 * Code of the event of a reminder sent, followed by the rowid of its level and CODE_SENT_SUFFIX
	 */
	const CODE_PREFIX = 'AC_DUNNING_';

	/**
	 * End of the code of the event of a reminder sent: the agenda shows it as an email
	 */
	const CODE_SENT_SUFFIX = '_SENTBYMAIL';

	/**
	 * Code of the event of a payment promise
	 */
	const CODE_PROMISE = 'AC_DUNNING_PROMISE';

	/**
	 * Code of the event recorded on an invoice when its penalty invoice is created, with the id of the penalty invoice in its extraparams
	 */
	const CODE_PENALTY_INVOICE = 'AC_DUNNING_PENALTYINV';

	/**
	 * Code of the event recorded on a thirdparty excluded from the reminders
	 */
	const CODE_EXCLUDED = 'AC_DUNNING_EXCLUDED';

	/**
	 * Code of the event of a phone call recorded on an invoice: in the history, the level does not change
	 */
	const CODE_CALL = 'AC_DUNNING_CALL';

	/**
	 * Type of the email templates of the module: not 'facture_send', so the reminder jobs of the core never take them.
	 * The core already knows it as a type of the invoices (FormMail::getEMailTemplate()).
	 */
	const TEMPLATE_TYPE = 'facture_relance';

	/**
	 * @var array<string,string> Ages of the aged balance and their language keys
	 */
	const AGINGS = array('aging_notdue' => 'DunningAgingNotDue', 'aging_30' => 'DunningAging30', 'aging_60' => 'DunningAging60', 'aging_90' => 'DunningAging90', 'aging_more' => 'DunningAgingMore');

	/**
	 * @var DoliDB Database handler
	 */
	public $db;

	/**
	 * @var int Entity, set by the scheduled job
	 */
	public $entity;

	/**
	 * @var string Error
	 */
	public $error = '';

	/**
	 * @var string[] Errors of the last sending, one per email not sent
	 */
	public $errors = array();

	/**
	 * @var string[] Warnings of the last sending: an email sent without the PDF of an invoice, a customer without email
	 */
	public $warnings = array();

	/**
	 * @var string Output of the last sending
	 */
	public $output = '';

	/**
	 * @var string[] Emails of the last sending sent without the PDF of an invoice: an error of the scheduled job, nobody reads its output at night
	 */
	private $missingfiles = array();

	/**
	 * @var array<string,CEmailTemplate|ModelMail|int> Email templates by level and language, searched once per run
	 */
	private $templates = array();

	/**
	 * @var int Id of the payment mode "direct debit", read once
	 */
	private $directdebitmode;


	/**
	 * Constructor
	 *
	 * @param	DoliDB	$db		Database handler
	 */
	public function __construct(DoliDB $db)
	{
		$this->db = $db;
	}

	/**
	 * Load the levels, active or not (a disabled level already sent keeps its rank)
	 *
	 * @return	array<int,stdClass>|int<-1,-1>	Levels by rowid sorted by number of days (template_label is empty if the template was deleted), -1 if error
	 */
	public function fetchLevels()
	{
		$sql = "SELECT l.rowid, l.label, l.nbdays, l.fk_c_type_contact, l.percustomer, l.byhand, l.joinnotice, l.fk_email_template, l.active, t.label as template_label";
		$sql .= " FROM ".$this->db->prefix()."dunning_level as l";
		$sql .= " LEFT JOIN ".$this->db->prefix()."c_email_templates as t ON t.rowid = l.fk_email_template";
		$sql .= " WHERE l.entity IN (".getEntity('dunning').")";
		$sql .= $this->db->order('l.nbdays', 'ASC');
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			dol_syslog(__METHOD__.' '.$this->error, LOG_ERR);
			return -1;
		}
		$levels = array();
		while ($obj = $this->db->fetch_object($resql)) {
			foreach (array('rowid', 'nbdays', 'fk_c_type_contact', 'percustomer', 'byhand', 'joinnotice', 'fk_email_template', 'active') as $field) {
				$obj->$field = (int) $obj->$field;
			}
			$obj->template_label = (string) $obj->template_label;
			$levels[$obj->rowid] = $obj;
		}

		return $levels;
	}

	/**
	 * Create or update a level of the invoices. A level is never deleted but disabled: the events of its reminders keep its rowid.
	 *
	 * @param	User	$user		User saving, must be an administrator
	 * @param	array{rowid:int,label:string,nbdays:int,fk_c_type_contact:int,percustomer:int,byhand?:int,joinnotice?:int,fk_email_template:int,active:int}	$level	Values of the level, rowid 0 to create it
	 * @return	int		Rowid of the level if OK, <0 if KO
	 * @see fetchLevels()
	 */
	public function saveLevel(User $user, array $level)
	{
		global $conf, $langs;

		$langs->loadLangs(array('admin', 'bills', 'dunning@dunning'));
		if (!$user->admin) {
			$this->error = $langs->trans('NotEnoughPermissions');
			return -1;
		}
		if ($level['label'] === '' || $level['fk_email_template'] <= 0) {
			$this->error = $langs->trans('ErrorFieldRequired', $langs->transnoentitiesnoconv($level['label'] === '' ? 'Label' : 'EmailTemplate'));
			return -1;
		}

		$values = array(
			'label' => "'".$this->db->escape(dol_trunc($level['label'], 128, 'right', 'UTF-8', 1))."'",
			'nbdays' => (int) $level['nbdays'],
			'fk_c_type_contact' => (int) $level['fk_c_type_contact'],
			'percustomer' => (int) $level['percustomer'],
			'byhand' => (int) ($level['byhand'] ?? 0),
			'joinnotice' => (int) ($level['joinnotice'] ?? 0),
			'fk_email_template' => (int) $level['fk_email_template'],
			'active' => (int) $level['active'],
		);
		// The same days as another level: refused before the unique key, whose error would abort the transaction with PostgreSQL
		$sql = "SELECT rowid FROM ".$this->db->prefix()."dunning_level WHERE entity = ".((int) $conf->entity);
		$sql .= " AND nbdays = ".((int) $level['nbdays'])." AND rowid <> ".((int) $level['rowid']);
		$resql = $this->db->query($sql);
		if (!$resql || $this->db->num_rows($resql)) {
			$this->error = ($resql ? $langs->trans('DunningErrorSameDays') : $this->db->lasterror());
			return -1;
		}
		if ($level['rowid'] > 0) {
			$sets = array();
			foreach ($values as $field => $value) {
				$sets[] = $field." = ".$value;
			}
			// @phan-suppress-next-line SqlInjection	(values cast or escaped above)
			$sql = "UPDATE ".$this->db->prefix()."dunning_level SET ".implode(', ', $sets)." WHERE rowid = ".((int) $level['rowid'])." AND entity = ".((int) $conf->entity);
		} else {
			// @phan-suppress-next-line SqlInjection	(fields written above)
			$sql = "INSERT INTO ".$this->db->prefix()."dunning_level (entity, ".implode(', ', array_keys($values)).")";
			// @phan-suppress-next-line SqlInjection	(values cast or escaped above)
			$sql .= " VALUES (".((int) $conf->entity).", ".implode(', ', $values).")";
		}
		if (!$this->db->query($sql)) {
			$this->error = ($this->db->lasterrno() == 'DB_ERROR_RECORD_ALREADY_EXISTS' ? $langs->trans('DunningErrorSameDays') : $this->db->lasterror());
			dol_syslog(__METHOD__.' '.$this->error, LOG_ERR);
			return -1;
		}

		return ($level['rowid'] > 0 ? (int) $level['rowid'] : $this->db->last_insert_id($this->db->prefix().'dunning_level'));
	}

	/**
	 * State of the reminders of one invoice. No access to the database.
	 * The next level is the first active level after the most advanced level sent: never a jump back, never two levels the same day,
	 * never a level before the due date once the invoice is due.
	 *
	 * @param	array<int,stdClass>	$levels		Levels by rowid sorted by number of days, as returned by fetchLevels()
	 * @param	int					$refdate	Reference date of the invoice (due date)
	 * @param	array<int,int>		$sent		Date of the reminder sent for each level, by rowid of level
	 * @param	int					$promise	Date of the payment promise, 0 if none
	 * @param	int					$startdate	Levels reached before this date are not sent automatically
	 * @param	int					$today		First hour of the day of the reading
	 * @param	bool				$beforedue	False for a direct debit: no level before the due date, the bank takes the money that day
	 * @return	stdClass			Object with last (level), lastdate, next (level), nextdate and auto (next level can be sent by the job: reached after the start date and not by hand)
	 */
	public function computeState(array $levels, $refdate, array $sent, $promise, $startdate, $today, $beforedue = true)
	{
		$state = (object) array('last' => null, 'lastdate' => 0, 'next' => null, 'nextdate' => 0, 'auto' => false);
		foreach ($sent as $levelid => $datep) {
			if (isset($levels[$levelid]) && (!$state->last || $levels[$levelid]->nbdays > $state->last->nbdays)) {
				$state->last = $levels[$levelid];
				$state->lastdate = $datep;
			}
		}
		foreach ($levels as $level) {
			if ($level->active && (!$state->last || $level->nbdays > $state->last->nbdays) && ($level->nbdays >= 0 || ($refdate > $today && $beforedue))) {
				$state->next = $level;
				break;
			}
		}
		if ($state->next) {
			$leveldate = dol_time_plus_duree($refdate, $state->next->nbdays, 'd', 0, 'tzserver');
			$state->nextdate = $leveldate;
			if ($state->last) {	// Wait for the gap between the two levels
				$state->nextdate = max($state->nextdate, dol_time_plus_duree(dol_get_first_hour($state->lastdate), $state->next->nbdays - $state->last->nbdays, 'd', 0, 'tzserver'));
			}
			if ($promise) {		// Nothing up to the promised day
				$state->nextdate = max($state->nextdate, dol_time_plus_duree(dol_get_first_hour($promise), 1, 'd', 0, 'tzserver'));
			}
			$state->auto = ($leveldate >= $startdate && empty($state->next->byhand));
		}

		return $state;
	}

	/**
	 * Unpaid customer invoices in the circuit of the reminders, with the state of their reminders.
	 * A missed day is caught up: an invoice is due when the date of its next level is today or before.
	 *
	 * @param	User		$user		User reading, a user without the right to see all customers only gets its own customers
	 * @param	int			$now		Date of the reading
	 * @param	int[]		$socids		Only the invoices of these thirdparties, all if empty
	 * @param	int			$saleid		Only the customers of this sales representative
	 * @param	int			$invoiceid	Only this invoice, even if no level is reached yet
	 * @param	bool		$all		All the invoices to pay, as a whole, even if no level is reached yet, disputed, excluded or by direct debit (statement of account)
	 * @return	array<int,stdClass>|int<-1,-1>	Invoices by id (see computeState() for the state, plus promise and due), -1 if error
	 */
	public function getInvoices(User $user, $now, array $socids = array(), $saleid = 0, $invoiceid = 0, $all = false)
	{
		global $conf, $langs;

		if (!$user->hasRight('dunning', 'read') || !$user->hasRight('facture', 'lire') || $user->socid > 0) {
			$this->error = $langs->trans('NotEnoughPermissions');
			return -1;
		}
		if (!$user->hasRight('societe', 'client', 'voir')) {
			$saleid = $user->id;
		}
		$levels = $this->fetchLevels();
		if (!is_array($levels)) {
			return -1;
		}
		$first = reset($levels);	// Fewest days, active or not: computeState() chooses the next level
		if (!$first && !$all) {
			return array();
		}
		$today = dol_get_first_hour($now);
		$startdate = dol_get_first_hour(getDolGlobalInt('DUNNING_START_DATE') ?: $now);

		// Amounts paid, credit notes and deposits used, like Societe::getOutstandingBills()
		$sql = "SELECT f.rowid, f.ref, f.type, f.fk_soc, f.fk_projet, COALESCE(f.date_lim_reglement, f.datef) as refdate, f.total_ttc, f.last_main_doc, f.fk_mode_reglement,";
		$sql .= " f.multicurrency_code, f.multicurrency_tx, f.multicurrency_total_ttc,";
		$sql .= " f.retained_warranty, f.retained_warranty_date_limit,";
		$sql .= " s.nom as socname, s.email, s.default_lang, s.tva_intra, s.siren, s.siret, s.ape, s.idprof4, s.idprof5, s.idprof6, s.euid, te.code as typent_code,";
		if (getDolGlobalInt('DUNNING_NOPENALTY_CATEGORY') > 0) {	// Customers who never pay penalties
			$sql .= " (SELECT COUNT(cs.fk_soc) FROM ".$this->db->prefix()."categorie_societe as cs WHERE cs.fk_soc = f.fk_soc AND cs.fk_categorie = ".getDolGlobalInt('DUNNING_NOPENALTY_CATEGORY').") as nopenalty,";
		} else {
			$sql .= " 0 as nopenalty,";
		}
		$sql .= " (SELECT SUM(pf.amount) FROM ".$this->db->prefix()."paiement_facture as pf WHERE pf.fk_facture = f.rowid) as paid,";
		$sql .= " (SELECT SUM(rc.amount_ttc) FROM ".$this->db->prefix()."societe_remise_except as rc, ".$this->db->prefix()."facture as fs";
		$sql .= " WHERE rc.fk_facture_source = fs.rowid AND rc.fk_facture = f.rowid AND fs.type IN (".$this->db->sanitize(Facture::TYPE_STANDARD.", ".Facture::TYPE_CREDIT_NOTE.", ".Facture::TYPE_SITUATION).")) as creditnotes,";
		$sql .= " (SELECT SUM(rc.amount_ttc) FROM ".$this->db->prefix()."societe_remise_except as rc, ".$this->db->prefix()."facture as fs";
		$sql .= " WHERE rc.fk_facture_source = fs.rowid AND rc.fk_facture = f.rowid AND fs.type = ".((int) Facture::TYPE_DEPOSIT).") as deposits";
		$sql .= " FROM ".$this->db->prefix()."facture as f";
		$sql .= " INNER JOIN ".$this->db->prefix()."societe as s ON s.rowid = f.fk_soc";
		$sql .= " LEFT JOIN ".$this->db->prefix()."c_typent as te ON te.id = s.fk_typent";
		$sql .= " WHERE f.entity IN (".getEntity('invoice', 0).")";	// One entity per run, like the reminder job of the core
		$sql .= " AND f.fk_statut = ".((int) Facture::STATUS_VALIDATED)." AND f.paye = 0";
		$sql .= " AND f.type IN (".$this->db->sanitize(Facture::TYPE_STANDARD.", ".Facture::TYPE_REPLACEMENT.", ".Facture::TYPE_DEPOSIT.", ".Facture::TYPE_SITUATION).")";
		if (!$all) {
			$sql .= " AND COALESCE(f.dispute_status, 0) <> 1";
		}
		if (getDolGlobalInt('DUNNING_EXCLUDED_CATEGORY') > 0 && !$all) {	// Also when the module Tags is disabled later
			$sql .= " AND NOT EXISTS (SELECT cs.fk_soc FROM ".$this->db->prefix()."categorie_societe as cs";
			$sql .= " WHERE cs.fk_soc = f.fk_soc AND cs.fk_categorie = ".getDolGlobalInt('DUNNING_EXCLUDED_CATEGORY').")";
		}
		if ($invoiceid > 0) {
			$sql .= " AND f.rowid = ".((int) $invoiceid);
		} elseif (!$all) {
			$sql .= " AND COALESCE(f.date_lim_reglement, f.datef) <= '".$this->db->idate(dol_time_plus_duree($today, -$first->nbdays, 'd', 0, 'tzserver'))."'";
		}
		if (!empty($socids)) {
			$sql .= " AND f.fk_soc IN (".$this->db->sanitize(implode(',', array_map('intval', $socids))).")";
		}
		if ($saleid > 0) {
			$sql .= " AND EXISTS (SELECT sc.fk_soc FROM ".$this->db->prefix()."societe_commerciaux as sc WHERE sc.fk_soc = f.fk_soc AND sc.fk_user = ".((int) $saleid).")";
		}
		$sql .= $this->db->order('refdate,f.rowid', 'ASC,ASC');
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			dol_syslog(__METHOD__.' '.$this->error, LOG_ERR);
			return -1;
		}
		$rows = array();
		$companies = array();	// One answer per customer: the object of the core is heavy to build
		$decimals = getDolGlobalInt('MAIN_MAX_DECIMALS_TOT', 2);	// Rounding of price2num(..., 'MT'), which reads the language at each call: too slow for many invoices
		while ($obj = $this->db->fetch_object($resql)) {
			$paid = round((float) $obj->paid + (float) $obj->creditnotes + (float) $obj->deposits, $decimals);
			$remain = round((float) $obj->total_ttc - $paid, $decimals);
			$refdate = (int) $this->db->jdate($obj->refdate);
			$parts = array();
			if ($remain > 0 && (float) $obj->retained_warranty > 0 && $obj->retained_warranty_date_limit) {
				// Like Facture::hasDelay(), the retained warranty is due at its own date: the rest is reminded first, then the warranty from its date
				$warranty = $this->getRetainedWarranty($obj);
				$warrantydate = (int) $this->db->jdate($obj->retained_warranty_date_limit);
				if ($warranty > 0 && $remain <= $warranty) {
					$refdate = max($refdate, $warrantydate);
				} elseif ($warranty > 0 && $all) {
					$parts = array(array($refdate, round($remain - $warranty, $decimals)), array(max($refdate, $warrantydate), $warranty));
				} elseif ($warranty > 0 && $warrantydate > $today) {
					$remain = round($remain - $warranty, $decimals);
				}
			}
			if ($remain > 0) {
				$rows[(int) $obj->rowid] = array('id' => (int) $obj->rowid, 'ref' => $obj->ref, 'socid' => (int) $obj->fk_soc, 'socname' => $obj->socname,
					'email' => (string) $obj->email, 'default_lang' => (string) $obj->default_lang, 'fk_projet' => (int) $obj->fk_projet,
					'last_main_doc' => (string) $obj->last_main_doc, 'refdate' => $refdate, 'total_ttc' => (float) $obj->total_ttc, 'paid' => $paid, 'remain' => $remain,
					'penaltysubject' => (!$obj->nopenalty && ($companies[$obj->fk_soc] ??= $this->isACompany($obj))), 'penaltyinvoice' => 0,
					'currency' => $conf->currency, 'mc_rate' => 1.0, 'mc_total' => (float) $obj->total_ttc, 'mc_paid' => $paid, 'mc_remain' => $remain,
					'installment' => '', 'installments' => array(), 'parts' => $parts, 'directdebit' => ((int) $obj->fk_mode_reglement == $this->getDirectDebitMode()));
				if ($obj->multicurrency_code && $obj->multicurrency_code != $conf->currency && (float) $obj->multicurrency_tx > 0) {	// Amounts in the currency of the invoice
					$rows[(int) $obj->rowid] = array_merge($rows[(int) $obj->rowid], array('currency' => $obj->multicurrency_code, 'mc_rate' => (float) $obj->multicurrency_tx,
						'mc_total' => (float) $obj->multicurrency_total_ttc, 'mc_remainbefore' => round((float) $obj->total_ttc - $paid, $decimals)));
				}
			}
		}
		if ($this->setForeignAmounts($rows, $decimals) < 0) {
			return -1;
		}
		if (empty($rows)) {
			return array();
		}
		if (isModEnabled('installments') && $this->applyInstallments($rows, $today, $decimals, $all) < 0) {
			return -1;	// Never reminded as a whole: the installments not due yet would be asked for
		}
		if ($this->forgetDirectDebitsInProgress($rows, $all) < 0) {
			return -1;
		}
		if (empty($rows)) {
			return array();
		}
		$this->markPenaltyInvoices($rows);

		$events = $this->getEvents(array_keys($rows));
		if (!is_array($events)) {
			return -1;
		}
		$sent = array();
		$promise = array();
		$promiseamount = array();
		foreach ($events as $event) {	// In the order they were recorded: the last one wins
			$reg = array();
			if ($event->code == self::CODE_PROMISE) {
				$promise[$event->fk_element] = $event->datep;
				$promiseamount[$event->fk_element] = array((float) (json_decode((string) $event->extraparams, true)['amount'] ?? 0), $event->datec);
			} elseif ($event->code == self::CODE_PENALTY_INVOICE) {
				$rows[$event->fk_element]['penaltyinvoice'] = (int) (json_decode((string) $event->extraparams, true)['invoice'] ?? 0);
			} elseif (preg_match('/^'.self::CODE_PREFIX.'(\d+)'.self::CODE_SENT_SUFFIX.'$/', $event->code, $reg) && $this->isSameInstallment($event, $rows[$event->fk_element]['installment'])) {
				$sent[$event->fk_element][(int) $reg[1]] = $event->datep;
			}
		}
		if ($this->forgetDeletedPenaltyInvoices($rows) < 0) {
			return -1;
		}
		$promisestatus = $this->getPromiseStatus($promise, $promiseamount, $today);
		if (!is_array($promisestatus)) {
			return -1;
		}
		$result = array();
		foreach ($rows as $id => $row) {
			$state = $this->computeState($levels, $row['refdate'], $sent[$id] ?? array(), $promise[$id] ?? 0, $startdate, $today, !$row['directdebit']);
			$result[$id] = (object) array_merge($row, (array) $state, array('promise' => $promise[$id] ?? 0, 'due' => ($state->next && $state->nextdate <= $today),
				'promiseamount' => ($promiseamount[$id][0] ?? 0.0), 'promisestatus' => ($promisestatus[$id] ?? '')));
		}

		return $result;
	}

	/**
	 * Paid and remaining amounts in the currency of the invoices in a foreign currency, like CommonInvoice::getRemainToPay(1):
	 * payments, credit notes and deposits in this currency. One query, only when such invoices are reminded.
	 *
	 * @param	array<int,array<string,mixed>>	$rows		Invoices being read by getInvoices(), changed in place
	 * @param	int								$decimals	Decimals of the totals
	 * @return	int											0 if OK, -1 if error
	 */
	private function setForeignAmounts(array &$rows, $decimals)
	{
		$ids = array();
		foreach ($rows as $id => $row) {
			if (isset($row['mc_remainbefore'])) {
				$ids[] = $id;
			}
		}
		if (empty($ids)) {
			return 0;
		}
		$sql = "SELECT f.rowid, (SELECT SUM(pf.multicurrency_amount) FROM ".$this->db->prefix()."paiement_facture as pf WHERE pf.fk_facture = f.rowid) as paid,";
		$sql .= " (SELECT SUM(rc.multicurrency_amount_ttc) FROM ".$this->db->prefix()."societe_remise_except as rc, ".$this->db->prefix()."facture as fs";	// Credit notes and deposits used
		$sql .= " WHERE rc.fk_facture_source = fs.rowid AND rc.fk_facture = f.rowid";
		$sql .= " AND fs.type IN (".$this->db->sanitize(Facture::TYPE_STANDARD.", ".Facture::TYPE_CREDIT_NOTE.", ".Facture::TYPE_SITUATION.", ".Facture::TYPE_DEPOSIT).")) as discounts";
		$sql .= " FROM ".$this->db->prefix()."facture as f WHERE f.rowid IN (".$this->db->sanitize(implode(',', $ids)).")";
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		while ($obj = $this->db->fetch_object($resql)) {
			$row = &$rows[(int) $obj->rowid];
			$row['mc_paid'] = round((float) $obj->paid + (float) $obj->discounts, $decimals);
			$remain = round($row['mc_total'] - $row['mc_paid'], $decimals);
			// A retained warranty not due yet lowers the rest in the currency of the company: the same share in the currency of the invoice
			$row['mc_remain'] = ($row['mc_remainbefore'] > 0 && $row['remain'] < $row['mc_remainbefore'] ? round($remain * $row['remain'] / $row['mc_remainbefore'], $decimals) : $remain);
			unset($row['mc_remainbefore'], $row);
		}

		return 0;
	}

	/**
	 * Invoices with a schedule of expected payments (module Echeances): reminded installment by installment. What is paid goes to the
	 * installments by date, like in the module Echeances; the reference date is the oldest unpaid installment, the rest to pay the unpaid
	 * part of the installments due (of the next one before its date), the late installments kept for the penalties. The installments never
	 * ask for more than the rest to pay of the invoice (an invoice lowered after its schedule was made), what the schedule misses goes to its last one.
	 * An installment is known by its due date: the module Echeances writes its lines again at each change of the schedule.
	 *
	 * @param	array<int,array<string,mixed>>	$rows		Invoices being read by getInvoices(), changed in place
	 * @param	int								$today		First hour of the day of the reading
	 * @param	int								$decimals	Decimals of the totals
	 * @param	bool							$whole		Statement of account: the rest to pay of the whole invoice, with its parts by date for the ages
	 * @return	int											0 if OK, -1 if the schedules could not be read (error set)
	 */
	private function applyInstallments(array &$rows, $today, $decimals, $whole = false)
	{
		global $langs;

		$sql = "SELECT s.fk_element, l.date_due, l.amount, l.fk_mode_reglement, l.fk_prelevement_demande FROM ".$this->db->prefix()."installments_line as l";
		$sql .= " INNER JOIN ".$this->db->prefix()."installments_schedule as s ON s.rowid = l.fk_schedule";
		$sql .= " WHERE s.element = 'facture' AND s.billing = 0 AND l.status <> 9";	// 9: installment abandoned
		$sql .= " AND s.fk_element IN (".$this->db->sanitize(implode(',', array_map('intval', array_keys($rows)))).")";
		$sql .= $this->db->order('s.fk_element,l.date_due,l.rang,l.rowid', 'ASC,ASC,ASC,ASC');
		$resql = $this->db->query($sql);
		if (!$resql) {
			$langs->load('dunning@dunning');
			$this->error = $langs->trans('DunningErrorInstallments', $this->db->lasterror());
			dol_syslog(__METHOD__.' '.$this->error, LOG_ERR);
			return -1;
		}
		$unpaid = array();
		$left = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$id = (int) $obj->fk_element;
			$rows[$id]['installmentdebits'][] = (int) $obj->fk_prelevement_demande;	// The requests of the module: the ones of the other installments do not stop this one
			$left[$id] ??= $rows[$id]['paid'];
			$paid = min((float) $obj->amount, max(0.0, $left[$id]));
			$left[$id] -= $paid;
			if (round((float) $obj->amount - $paid, $decimals) > 0) {
				$unpaid[$id][] = array(substr((string) $obj->date_due, 0, 10), dol_get_first_hour((int) $this->db->jdate($obj->date_due)), round((float) $obj->amount - $paid, $decimals), (float) $obj->amount,
					(int) $obj->fk_mode_reglement, (int) $obj->fk_prelevement_demande);
			}
		}
		foreach ($unpaid as $id => $installments) {
			$left = $rows[$id]['remain'];
			$parts = array();	// Unpaid part of each installment, within the rest to pay of the invoice
			foreach ($installments as $installment) {
				$part = min($installment[2], max(0.0, $left));
				$left = round($left - $part, $decimals);
				$parts[] = array($installment[1], $part);
			}
			$parts[count($parts) - 1][1] = round($parts[count($parts) - 1][1] + max(0.0, $left), $decimals);
			$due = 0.0;
			$amount = 0.0;
			$late = array();
			foreach ($installments as $i => $installment) {
				$due += ($installment[1] <= $today ? $parts[$i][1] : 0.0);
				$amount += ($installment[1] <= $today ? $installment[3] - $installment[2] + $parts[$i][1] : 0.0);	// Its paid part and its rest
				if ($installment[1] < $today && $parts[$i][1] > 0) {
					$late[] = $parts[$i];
				}
			}
			if ($whole) {	// Statement of account: the whole invoice, from its oldest unpaid installment
				$rows[$id] = array_merge($rows[$id], array('refdate' => $installments[0][1], 'installments' => $late, 'parts' => $parts));
				continue;
			}
			$remain = round($due ?: $parts[0][1], $decimals);
			$amount = ($due ? $amount : $installments[0][3] - $installments[0][2] + $parts[0][1]);	// Amount of the installments reminded, shown in the email
			$ratio = ($rows[$id]['total_ttc'] != 0 ? $rows[$id]['mc_total'] / $rows[$id]['total_ttc'] : 1.0);
			$directdebit = ($installments[0][4] ? $installments[0][4] == $this->getDirectDebitMode() : $rows[$id]['directdebit']);	// Mode of the installment, else of the invoice
			$rows[$id] = array_merge($rows[$id], array('installment' => $installments[0][0], 'refdate' => $installments[0][1], 'remain' => $remain, 'installments' => $late, 'directdebit' => $directdebit,
				'installmentdebit' => $installments[0][5],
				'mc_remain' => round($remain * $ratio, $decimals), 'mc_installments' => round($amount * $ratio, $decimals)));
		}

		return 0;
	}

	/**
	 * A penalty invoice deleted by a user (a draft) can be created again: its event stays in the agenda, but the invoice is gone
	 *
	 * @param	array<int,array<string,mixed>>	$rows	Invoices being read by getInvoices(), changed in place
	 * @return	int										0 if OK, -1 if error
	 */
	private function forgetDeletedPenaltyInvoices(array &$rows)
	{
		$ids = array_filter(array_column($rows, 'penaltyinvoice'));
		if (empty($ids)) {
			return 0;
		}
		$resql = $this->db->query("SELECT rowid FROM ".$this->db->prefix()."facture WHERE rowid IN (".$this->db->sanitize(implode(',', array_map('intval', $ids))).")");
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		$existing = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$existing[(int) $obj->rowid] = 1;
		}
		foreach ($rows as $id => $row) {
			if ($row['penaltyinvoice'] && empty($existing[$row['penaltyinvoice']])) {
				$rows[$id]['penaltyinvoice'] = 0;
			}
		}

		return 0;
	}

	/**
	 * A direct debit in progress (request waiting, or its order not credited yet): the bank takes the money, no reminder; after a rejection,
	 * the reminders go on. With a payment schedule, only the request of the installment reminded (or a request made on the invoice by hand)
	 * stops it, not the one of a later installment.
	 *
	 * @param	array<int,array<string,mixed>>	$rows		Invoices being read by getInvoices(), changed in place
	 * @param	bool							$markonly	Statement of account: the invoice stays, with the date of the request in debitinprogress
	 * @return	int											0 if OK, -1 if error
	 */
	private function forgetDirectDebitsInProgress(array &$rows, $markonly = false)
	{
		if (empty($rows)) {
			return 0;
		}
		$sql = "SELECT pd.rowid, pd.fk_facture, pd.date_demande FROM ".$this->db->prefix()."prelevement_demande as pd";
		$sql .= " LEFT JOIN ".$this->db->prefix()."prelevement_bons as pb ON pb.rowid = pd.fk_prelevement_bons";
		$sql .= " WHERE pd.fk_facture IN (".$this->db->sanitize(implode(',', array_map('intval', array_keys($rows)))).")";
		$sql .= " AND (pd.traite = 0 OR pb.statut IN (0, 1))";	// BonPrelevement::STATUS_DRAFT and STATUS_TRANSFERED: not credited yet
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		while ($obj = $this->db->fetch_object($resql)) {
			$id = (int) $obj->fk_facture;
			$row = $rows[$id] ?? null;
			if ($row && ($markonly || (int) $obj->rowid == ($row['installmentdebit'] ?? 0) || !in_array((int) $obj->rowid, $row['installmentdebits'] ?? array()))) {	// Without schedule, or marked only: any request
				if ($markonly) {
					$rows[$id]['debitinprogress'] = (int) $this->db->jdate($obj->date_demande);
				} else {
					unset($rows[$id]);
				}
			}
		}

		return 0;
	}

	/**
	 * The invoices of penalties made by the module owe no penalties themselves: an event on their invoice of origin keeps their id
	 *
	 * @param	array<int,array<string,mixed>>	$rows	Invoices being read by getInvoices(), changed in place
	 * @return	void
	 */
	private function markPenaltyInvoices(array &$rows)
	{
		$sql = "SELECT extraparams FROM ".$this->db->prefix()."actioncomm WHERE code = '".$this->db->escape(self::CODE_PENALTY_INVOICE)."' AND entity IN (".getEntity('agenda').")";
		$resql = $this->db->query($sql);
		while ($resql && ($obj = $this->db->fetch_object($resql))) {
			$id = (int) (json_decode((string) $obj->extraparams, true)['invoice'] ?? 0);
			if (isset($rows[$id])) {
				$rows[$id]['penaltysubject'] = false;
			}
		}
	}

	/**
	 * Id of the payment mode "direct debit" (code PRE)
	 *
	 * @return	int		Id, -1 if none
	 */
	private function getDirectDebitMode()
	{
		if (!isset($this->directdebitmode)) {
			$this->directdebitmode = (int) dol_getIdFromCode($this->db, 'PRE', 'c_paiement', 'code', 'id', 1);
			$this->directdebitmode = ($this->directdebitmode > 0 ? $this->directdebitmode : -1);	// Never the mode 0 of an invoice without mode
		}

		return $this->directdebitmode;
	}

	/**
	 * Tell if a reminder sent is one of an installment: without installment (no schedule, module Echeances disabled), all reminders count
	 *
	 * @param	stdClass	$event			Event of a reminder sent
	 * @param	string		$installment	Due date of the installment reminded (Y-m-d), '' for the whole invoice
	 * @return	bool						True if the event counts for it
	 */
	private function isSameInstallment(stdClass $event, $installment)
	{
		return $installment === '' || (string) (json_decode((string) $event->extraparams, true)['installment'] ?? '') === $installment;
	}

	/**
	 * State of the promises with an amount: kept when the payments received between the promise and the end of the promised day reach it,
	 * not kept when the promised day is over without them, pending before
	 *
	 * @param	array<int,int>					$promise		Promised day by invoice
	 * @param	array<int,array{0:float,1:int}>	$promiseamount	Amount promised and date of the promise by invoice
	 * @param	int								$today			First hour of the day of the reading
	 * @return	array<int,string>|int<-1,-1>	'kept', 'notkept' or 'pending' by invoice with a promised amount, -1 if error
	 */
	private function getPromiseStatus(array $promise, array $promiseamount, $today)
	{
		$ids = array();
		foreach ($promiseamount as $id => $info) {
			if ($info[0] > 0) {
				$ids[] = $id;
			}
		}
		if (empty($ids)) {
			return array();
		}
		$sql = "SELECT pf.fk_facture, p.datep, pf.amount FROM ".$this->db->prefix()."paiement_facture as pf";
		$sql .= " INNER JOIN ".$this->db->prefix()."paiement as p ON p.rowid = pf.fk_paiement";
		$sql .= " WHERE pf.fk_facture IN (".$this->db->sanitize(implode(',', $ids)).")";
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		$paid = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$id = (int) $obj->fk_facture;
			$datep = (int) $this->db->jdate($obj->datep);
			$end = dol_time_plus_duree(dol_get_first_hour($promise[$id]), 1, 'd', 0, 'tzserver');
			if ($datep >= dol_get_first_hour($promiseamount[$id][1]) && $datep < $end) {
				$paid[$id] = ($paid[$id] ?? 0) + (float) $obj->amount;
			}
		}
		$status = array();
		foreach ($ids as $id) {
			$kept = ((float) price2num($paid[$id] ?? 0, 'MT') >= $promiseamount[$id][0]);
			$status[$id] = ($kept ? 'kept' : ($today > dol_get_first_hour($promise[$id]) ? 'notkept' : 'pending'));
		}

		return $status;
	}

	/**
	 * Customers in the circuit of the reminders: one line per customer with an invoice whose level was sent, is due now, or is promised.
	 * The list of the customers to remind and the dashboard both count with it.
	 *
	 * @param	User	$user		User reading, see getInvoices()
	 * @param	int		$now		Date of the reading
	 * @param	int		$saleid		Only the customers of this sales representative
	 * @param	int		$dueonly	1 = only the customers with a reminder to send
	 * @return	array<int,array{socid:int,socname:string,nb:int,remain:float,aging_notdue:float,aging_30:float,aging_60:float,aging_90:float,aging_more:float,level:?stdClass,leveldate:int,promise:int,promisestatus:string,next:?stdClass,nextdate:int,due:bool,byhand:bool}>|int<-1,-1>	Customers by id, -1 if error
	 */
	public function getCustomers(User $user, $now, $saleid = 0, $dueonly = 0)
	{
		$rows = $this->getInvoices($user, $now, array(), $saleid);
		if (!is_array($rows)) {
			return -1;
		}
		$customers = array();
		foreach ($rows as $row) {
			if (!$row->last && !$row->due && !$row->promise) {
				continue;
			}
			$customer = $customers[$row->socid] ?? array_merge(array('socid' => $row->socid, 'socname' => $row->socname, 'nb' => 0, 'remain' => 0.0,
				'level' => null, 'leveldate' => 0, 'promise' => 0, 'promisestatus' => '', 'next' => null, 'nextdate' => 0, 'due' => false, 'byhand' => false), $this->getAging(array(), $now));
			$customer['nb']++;
			$customer['remain'] += $row->remain;
			foreach ($this->getAging(array($row), $now) as $key => $amount) {
				$customer[$key] += $amount;
			}
			if ($row->last && (!$customer['level'] || $row->last->nbdays > $customer['level']->nbdays)) {
				$customer['level'] = $row->last;
				$customer['leveldate'] = $row->lastdate;
			}
			if ($row->next && (!$customer['next'] || $row->nextdate < $customer['nextdate'])) {
				$customer['next'] = $row->next;
				$customer['nextdate'] = $row->nextdate;
			}
			$customer['promise'] = max($customer['promise'], $row->promise);
			foreach (array('notkept', 'pending', 'kept') as $status) {	// The worst state of the promises of the customer
				if ($row->promisestatus == $status || $customer['promisestatus'] == $status) {
					$customer['promisestatus'] = $status;
					break;
				}
			}
			$customer['due'] = ($customer['due'] || $row->due);
			$customer['byhand'] = ($customer['byhand'] || ($row->due && !$row->auto));
			$customers[$row->socid] = $customer;
		}
		foreach ($customers as $socid => $customer) {
			if ($dueonly && !$customer['due']) {
				unset($customers[$socid]);
			}
		}

		return $customers;
	}

	// phpcs:disable PEAR.NamingConventions.ValidFunctionName.ScopeNotCamelCaps
	/**
	 * Indicator of the dashboard: customers with a reminder to send, late when it waits since before today (a level by hand, or an error)
	 *
	 * @param	User	$user	User reading, who must be allowed to act on the reminders
	 * @return	WorkboardResponse|int<-1,-1>	Indicator, -1 if KO
	 * @see getCustomers()
	 */
	public function load_board(User $user)
	{
		// phpcs:enable
		global $langs;

		if (!$user->hasRight('dunning', 'write')) {
			return -1;
		}
		$now = dol_now();
		$customers = $this->getCustomers($user, $now, 0, 1);
		if (!is_array($customers)) {
			return -1;
		}
		require_once DOL_DOCUMENT_ROOT.'/core/class/workboardresponse.class.php';
		$langs->load('dunning@dunning');
		$response = new WorkboardResponse();
		$response->warning_delay = 0;
		$response->label = $langs->trans('DunningCustomersToRemind');
		$response->url = dol_buildpath('/dunning/list.php', 1).'?search_due=1&mainmenu=billing&leftmenu=dunning';
		$response->url_late = $response->url;
		$response->img = img_object('', 'bill');
		$response->nbtodo = count($customers);
		$today = dol_get_first_hour($now);
		foreach ($customers as $customer) {
			$response->nbtodolate += ($customer['nextdate'] < $today ? 1 : 0);
		}

		return $response;
	}

	/**
	 * Events of the reminders and promises of invoices: memory of the engine and history of the tab of the invoice
	 *
	 * @param	int[]	$invoiceids		Ids of invoices
	 * @return	array<int,stdClass>|int<-1,-1>	Events in the order they were recorded (id, fk_element, code, label, datep, email_to), -1 if error
	 */
	public function getEvents(array $invoiceids)
	{
		if (empty($invoiceids)) {
			return array();
		}
		$sql = "SELECT a.id, a.fk_element, a.code, a.label, a.datep, a.datec, a.email_to, a.extraparams";
		$sql .= " FROM ".$this->db->prefix()."actioncomm as a";
		$sql .= " WHERE a.entity IN (".getEntity('agenda').") AND a.elementtype = 'invoice'";
		$sql .= " AND a.fk_element IN (".$this->db->sanitize(implode(',', array_map('intval', $invoiceids))).")";
		$sql .= " AND a.code LIKE '".$this->db->escape($this->db->escapeforlike(self::CODE_PREFIX))."%'";
		$sql .= $this->db->order('a.id', 'ASC');
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			dol_syslog(__METHOD__.' '.$this->error, LOG_ERR);
			return -1;
		}
		$events = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$obj->fk_element = (int) $obj->fk_element;
			$obj->datep = (int) $this->db->jdate($obj->datep);
			$obj->datec = (int) $this->db->jdate($obj->datec);
			$events[] = $obj;
		}

		return $events;
	}

	/**
	 * Recipients of the next level of invoices: contacts of the invoice of the type of the level,
	 * else default contacts of the thirdparty of this type, else email of the thirdparty
	 *
	 * @param	stdClass[]	$rows	Invoices as returned by getInvoices(), whatever the keys
	 * @return	array<int,string[]>|int<-1,-1>	Emails by id of invoice (empty if none), -1 if error
	 */
	public function getRecipients(array $rows)
	{
		$types = array();
		foreach ($rows as $row) {
			if ($row->next && $row->next->fk_c_type_contact > 0) {
				$types[] = $row->next->fk_c_type_contact;
			}
		}
		$emails = array();
		if (!empty($types)) {
			$sql = "SELECT 'i' as src, ec.element_id as id, ec.fk_c_type_contact as type, sp.email";
			$sql .= " FROM ".$this->db->prefix()."element_contact as ec";
			$sql .= " INNER JOIN ".$this->db->prefix()."socpeople as sp ON sp.rowid = ec.fk_socpeople";
			$sql .= " INNER JOIN ".$this->db->prefix()."c_type_contact as tc ON tc.rowid = ec.fk_c_type_contact";
			$sql .= " WHERE ec.element_id IN (".$this->db->sanitize(implode(',', array_map('intval', array_column($rows, 'id')))).")";
			$sql .= " AND ec.fk_c_type_contact IN (".$this->db->sanitize(implode(',', array_map('intval', $types))).")";
			$sql .= " AND ec.statut = 4 AND tc.element = 'facture' AND tc.source = 'external' AND tc.active = 1";
			$sql .= " AND sp.statut = 1 AND sp.email <> ''";
			$sql .= " UNION ALL SELECT 's', sc.fk_soc, sc.fk_c_type_contact, sp.email";
			$sql .= " FROM ".$this->db->prefix()."societe_contacts as sc";
			$sql .= " INNER JOIN ".$this->db->prefix()."socpeople as sp ON sp.rowid = sc.fk_socpeople";
			$sql .= " INNER JOIN ".$this->db->prefix()."c_type_contact as tc ON tc.rowid = sc.fk_c_type_contact";
			$sql .= " WHERE sc.entity IN (".getEntity('societe').") AND sc.fk_soc IN (".$this->db->sanitize(implode(',', array_map('intval', array_column($rows, 'socid')))).")";
			$sql .= " AND sc.fk_c_type_contact IN (".$this->db->sanitize(implode(',', array_map('intval', $types))).")";
			$sql .= " AND tc.element = 'facture' AND tc.source = 'external' AND tc.active = 1";
			$sql .= " AND sp.statut = 1 AND sp.email <> ''";
			$resql = $this->db->query($sql);
			if (!$resql) {
				$this->error = $this->db->lasterror();
				dol_syslog(__METHOD__.' '.$this->error, LOG_ERR);
				return -1;
			}
			while ($obj = $this->db->fetch_object($resql)) {
				$emails[$obj->src][(int) $obj->id][(int) $obj->type][] = $obj->email;
			}
		}
		$recipients = array();
		foreach ($rows as $row) {
			$type = ($row->next ? $row->next->fk_c_type_contact : 0);
			if (!empty($emails['i'][$row->id][$type])) {
				$recipients[$row->id] = array_values(array_unique($emails['i'][$row->id][$type]));
			} elseif (!empty($emails['s'][$row->socid][$type])) {
				$recipients[$row->id] = array_values(array_unique($emails['s'][$row->socid][$type]));
			} else {
				$recipients[$row->id] = ($row->email ? array($row->email) : array());
			}
		}

		return $recipients;
	}

	/**
	 * Email template of a level in the language of the thirdparty: the template with the same label in this language, else the template of the level.
	 * Only the templates of the module (column module = 'dunning'): the page of the email templates of the core never writes this column and lets a
	 * user change only his own templates, so a user can not change the text sent to the customers by creating a template with the same label.
	 *
	 * @param	stdClass	$level			Level
	 * @param	Translate	$outputlangs	Language of the thirdparty
	 * @param	User		$user			User sending (not used: the public templates only, never the private one of the user sending)
	 * @param	bool		$bylang			False for a customer without language: the template chosen for the level, in its own language
	 * @return	CEmailTemplate|ModelMail|int<-1,-1>	Template, -1 if not found (never the generic text of the core)
	 * @see adoptTemplate()
	 */
	public function getTemplate(stdClass $level, Translate $outputlangs, User $user, $bylang = true)
	{
		$key = $level->rowid.'_'.($bylang ? $outputlangs->defaultlang : 'level');
		if (!isset($this->templates[$key])) {
			$found = $this->findTemplate($level, $bylang ? (string) $outputlangs->defaultlang : '');
			$tpl = -1;
			if ($found) {	// Read by the core, which skips the template of a disabled module: nothing is sent while the module is disabled
				$formmail = new FormMail($this->db);
				$tpl = $formmail->getEMailTemplate($this->db, $found['type'], new User($this->db), $outputlangs, $found['id']);
			}
			$this->templates[$key] = ((is_object($tpl) && $tpl->id > 0) ? $tpl : -1);	// An unknown id gives the generic text "send invoice" without id
		}

		return $this->templates[$key];
	}

	/**
	 * Template of the module of a level: the one with the label of the template of the level in the language (else in the main language, else
	 * without language), else the template of the level itself. The templates of 1.5.0 are of type 'facture_send' until the module is enabled again.
	 *
	 * @param	stdClass	$level	Level
	 * @param	string		$lang	Language of the customer, '' for the template of the level
	 * @return	array{id:int,type:string}|null	Id and type of the template, null if none
	 */
	private function findTemplate(stdClass $level, $lang)
	{
		$main = explode('_', $lang)[0];
		$main = $main.'_'.strtoupper($main);
		$sql = "SELECT rowid, type_template, label, lang FROM ".$this->db->prefix()."c_email_templates";
		$sql .= " WHERE module = 'dunning' AND type_template IN ('".$this->db->escape(self::TEMPLATE_TYPE)."', 'facture_send')";
		$sql .= " AND private = 0 AND active = 1 AND entity IN (".getEntity('c_email_templates').")";
		$sql .= " AND (rowid = ".((int) $level->fk_email_template);
		if ($lang !== '' && $level->template_label !== '') {
			$sql .= " OR label = '".$this->db->escape($level->template_label)."'";
		}
		$sql .= ")".$this->db->order('position,rowid', 'ASC,ASC');
		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__.' '.$this->db->lasterror(), LOG_ERR);
			return null;
		}
		$found = null;
		$best = 9;
		while ($obj = $this->db->fetch_object($resql)) {
			// Rank: the language of the customer, its main language, no language, then the template of the level
			$rank = ((int) $obj->rowid == $level->fk_email_template ? 3 : 9);
			if ($lang !== '' && $obj->label === $level->template_label) {
				$rank = min($rank, (string) $obj->lang === $lang ? 0 : ((string) $obj->lang === $main ? 1 : ((string) $obj->lang === '' ? 2 : 9)));
			}
			if ($rank < $best) {
				$best = $rank;
				$found = array('id' => (int) $obj->rowid, 'type' => (string) $obj->type_template);
			}
		}

		return $found;
	}

	/**
	 * Templates the module can send, by type: those of the module, and the public templates of its type that an administrator can adopt
	 *
	 * @return	array<int,stdClass>|int<-1,-1>	Templates by rowid (label, lang, topic, module, fk_user, type_template), -1 if error
	 * @see adoptTemplate()
	 */
	public function getModuleTemplates()
	{
		$sql = "SELECT rowid, label, lang, topic, module, fk_user, type_template FROM ".$this->db->prefix()."c_email_templates";
		$sql .= " WHERE entity IN (".getEntity('c_email_templates').") AND private = 0 AND active = 1";
		$sql .= " AND (type_template = '".$this->db->escape(self::TEMPLATE_TYPE)."' OR (module = 'dunning' AND type_template = 'facture_send'))";
		$sql .= $this->db->order('label,lang', 'ASC,ASC');
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		$templates = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$templates[(int) $obj->rowid] = $obj;
		}

		return $templates;
	}

	/**
	 * Adopt a template of the type of the module: the module sends it from then on. Its owner is removed, so only an administrator can change it.
	 *
	 * @param	User	$user	Administrator
	 * @param	int		$id		Rowid of the template
	 * @return	int				1 if adopted, 0 if not adoptable (not of the type, private, already of the module), -1 if error
	 */
	public function adoptTemplate(User $user, $id)
	{
		global $langs;

		if (!$user->admin) {
			$this->error = $langs->trans('NotEnoughPermissions');
			return -1;
		}
		$sql = "UPDATE ".$this->db->prefix()."c_email_templates SET module = 'dunning', fk_user = NULL";
		$sql .= " WHERE rowid = ".((int) $id)." AND entity IN (".getEntity('c_email_templates').") AND private = 0";
		$sql .= " AND type_template = '".$this->db->escape(self::TEMPLATE_TYPE)."' AND (module IS NULL OR module = '')";
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return -1;
		}

		return $this->db->affected_rows($resql) > 0 ? 1 : 0;
	}

	/**
	 * Substitution keys of the module for one email, and the usual keys of the remain set to the total of its invoices
	 *
	 * @param	stdClass[]	$group			Invoices of the email, the oldest first
	 * @param	stdClass	$level			Level sent
	 * @param	Translate	$outputlangs	Language of the email
	 * @param	int			$now			Date of the sending
	 * @return	array<string,string>		Substitution keys
	 */
	public function getSubstitutions(array $group, stdClass $level, Translate $outputlangs, $now)
	{
		$late = 0;
		$amounts = array();
		$totals = array();	// By currency: rest to pay, penalties, indemnity
		foreach ($group as $key => $row) {
			$amounts[$key] = $this->getPenalties($row, $now);	// In the currency of the company: converted at the rate of the invoice
			$late = max($late, $amounts[$key]['days']);
			$total = $totals[$row->currency] ?? array('remain' => 0.0, 'penalties' => 0.0, 'indemnity' => 0.0);
			$total['remain'] += $row->mc_remain;
			$total['penalties'] += $amounts[$key]['penalties'] * $row->mc_rate;
			$total['indemnity'] += $amounts[$key]['indemnity'] * $row->mc_rate;
			$totals[$row->currency] = $total;
		}
		$withpenalties = ($this->formatTotals($totals, array('penalties', 'indemnity'), $outputlangs) !== '');	// A column only when something is due
		$withlink = $this->canPayOnline();
		$debits = 0;
		$haslink = false;
		$table = '<table border="1" cellpadding="4" style="border-collapse: collapse"><tr><th>'.$outputlangs->trans('Ref').'</th><th>'.$outputlangs->trans('DateDue').'</th>';
		$table .= '<th>'.$outputlangs->trans('DunningDaysLate').'</th><th>'.$outputlangs->trans('AmountTTC').'</th><th>'.$outputlangs->trans('AlreadyPaid').'</th><th>'.$outputlangs->trans('RemainderToPay').'</th>';
		$table .= ($withpenalties ? '<th>'.$outputlangs->trans('DunningPenaltiesColumn').'</th>' : '').'</tr>';
		foreach ($group as $key => $row) {
			$installment = ($row->installment !== '');	// Payment schedule: the installments reminded, not the whole invoice
			$payableonline = ($withlink && empty($row->debitinprogress));
			$haslink = $haslink || $payableonline;
			$table .= '<tr><td>'.($payableonline ? '<a href="'.dolPrintHTMLForAttributeUrl(getOnlinePaymentUrl(0, 'invoice', $row->ref)).'">'.dolPrintLabel($row->ref).'</a>' : dolPrintLabel($row->ref));
			$table .= ($installment ? '<br>'.dolPrintLabel($outputlangs->transnoentitiesnoconv('DunningInstallmentOf', dol_print_date($row->refdate, 'day', 'tzserver', $outputlangs))) : '');
			if (!empty($row->debitinprogress)) {	// Statement of account: the bank takes the money, not to pay by transfer
				$table .= '<br>'.$outputlangs->trans('DunningDirectDebitInProgress');
				$debits++;
			}
			$table .= '</td>';
			$table .= '<td>'.dol_print_date($row->refdate, 'day', 'tzserver', $outputlangs).'</td><td style="text-align: right">'.$amounts[$key]['days'].'</td>';
			$table .= '<td style="text-align: right">'.price($installment ? $row->mc_installments : $row->mc_total, 0, $outputlangs, 1, -1, -1, $row->currency).'</td>';
			$table .= '<td style="text-align: right">'.price($installment ? $row->mc_installments - $row->mc_remain : $row->mc_paid, 0, $outputlangs, 1, -1, -1, $row->currency).'</td>';	// Payments, credit notes and deposits used
			$table .= '<td style="text-align: right">'.price($row->mc_remain, 0, $outputlangs, 1, -1, -1, $row->currency).'</td>';
			$table .= ($withpenalties ? '<td style="text-align: right">'.price(($amounts[$key]['penalties'] + $amounts[$key]['indemnity']) * $row->mc_rate, 0, $outputlangs, 1, -1, -1, $row->currency).'</td>' : '').'</tr>';
		}
		$formatted = $this->formatTotals($totals, array('remain'), $outputlangs);
		$withall = $this->formatTotals($totals, array('remain', 'penalties', 'indemnity'), $outputlangs);
		$parts = array();
		if ($this->formatTotals($totals, array('penalties'), $outputlangs) !== '') {
			$parts[] = $outputlangs->transnoentitiesnoconv('DunningPenaltiesTextPenalties', $this->formatTotals($totals, array('penalties'), $outputlangs), price($this->getSetupNumber('DUNNING_PENALTY_RATE'), 0, $outputlangs));
		}
		if ($this->formatTotals($totals, array('indemnity'), $outputlangs) !== '') {
			$parts[] = $outputlangs->transnoentitiesnoconv('DunningPenaltiesTextIndemnity', $this->formatTotals($totals, array('indemnity'), $outputlangs));
		}
		$plural = ($this->formatTotals($totals, array('penalties'), $outputlangs) !== '');	// The indemnity alone "is due"
		$text = ($parts ? $outputlangs->transnoentitiesnoconv($plural ? 'DunningPenaltiesText' : 'DunningPenaltiesTextOne', implode(' '.$outputlangs->transnoentitiesnoconv('and').' ', $parts), $withall) : '');
		$single = (count($totals) == 1 ? reset($totals)['remain'] : array_sum(array_column($group, 'remain')));	// Else in the currency of the company

		return array(
			'__DUNNING_LEVEL__' => $level->label,
			'__DUNNING_DAYS_LATE__' => (string) $late,
			'__DUNNING_INVOICES__' => $table.'</table>'.($haslink ? '<br>'.$outputlangs->trans('DunningPayOnline') : '').($debits ? '<br>'.$outputlangs->trans('DunningDirectDebitNoTransfer') : ''),
			'__DUNNING_TOTAL_REMAIN__' => $formatted,
			'__DUNNING_PENALTIES__' => $this->formatTotals($totals, array('penalties'), $outputlangs, true),
			'__DUNNING_INDEMNITY__' => $this->formatTotals($totals, array('indemnity'), $outputlangs, true),
			'__DUNNING_TOTAL_WITH_PENALTIES__' => $withall,
			'__DUNNING_PENALTIES_TEXT__' => $text,
			'__AMOUNT_REMAIN__' => (string) price2num($single, 'MT'),
			'__AMOUNT_REMAIN_FORMATTED__' => $formatted,
			'__AMOUNT_REMAIN_FORMATED__' => $formatted,	// Old spelling kept by the core
		);
	}

	/**
	 * Tell if the references of the emails link to the online payment page: an online payment module is enabled (the test of the card of an invoice)
	 * and the security key is set, else the reference of the link could be changed to open the page of the invoice of another customer
	 *
	 * @return	bool	True if the links are written
	 */
	private function canPayOnline()
	{
		return getDolGlobalString('PAYMENT_SECURITY_TOKEN') !== '' && count(getValidOnlinePaymentMethods('')) > 0;
	}

	/**
	 * Amounts of several currencies in one text: "1 200,00 € + 300,00 US$"
	 *
	 * @param	array<string,array{remain:float,penalties:float,indemnity:float}>	$totals		Amounts by currency
	 * @param	string[]															$fields		Fields added for each currency
	 * @param	Translate															$outputlangs	Language
	 * @param	bool																$zero		True to show a zero amount, else an empty text when everything is zero
	 * @return	string																			Text
	 */
	private function formatTotals(array $totals, array $fields, Translate $outputlangs, $zero = false)
	{
		$texts = array();
		foreach ($totals as $currency => $total) {
			$amount = 0.0;
			foreach ($fields as $field) {
				$amount += $total[$field];
			}
			if ($zero || (float) price2num($amount, 'MT') != 0) {
				$texts[] = price($amount, 0, $outputlangs, 1, -1, 'MT', (string) $currency);
			}
		}

		return implode(' + ', $texts);
	}

	/**
	 * Aged balance of invoices: rest to pay not due yet, late 1 to 30 days, 31 to 60, 61 to 90, more than 90 (currency of the company)
	 *
	 * @param	stdClass[]	$rows	Invoices as returned by getInvoices()
	 * @param	int			$now	Date of the reading
	 * @return	array{aging_notdue:float,aging_30:float,aging_60:float,aging_90:float,aging_more:float}	Amounts by age
	 */
	public function getAging(array $rows, $now)
	{
		$aging = array_fill_keys(array_keys(self::AGINGS), 0.0);
		foreach ($rows as $row) {	// An invoice of the statement with a payment schedule: each installment at its own age
			foreach (empty($row->parts) ? array(array($row->refdate, $row->remain)) : $row->parts as $part) {
				$days = $this->daysLate($part[0], $now);
				$key = ($days <= 0 ? 'aging_notdue' : ($days <= 30 ? 'aging_30' : ($days <= 60 ? 'aging_60' : ($days <= 90 ? 'aging_90' : 'aging_more'))));
				$aging[$key] += $part[1];
			}
		}

		return $aging;
	}

	/**
	 * Days late of an invoice, 0 before its reference date. Rounded, as a day lasts 23 or 25 hours at a clock change.
	 *
	 * @param	int		$refdate	Reference date of the invoice (first hour of the day)
	 * @param	int		$now		Date of the reading
	 * @return	int					Days late
	 */
	private function daysLate($refdate, $now)
	{
		return max(0, (int) round((dol_get_first_hour($now) - $refdate) / 86400));
	}

	/**
	 * Retained warranty of an invoice, computed by the core
	 *
	 * @param	stdClass	$obj	Invoice as read by getInvoices(): rowid, type, total_ttc, retained_warranty
	 * @return	float				Amount of the retained warranty, <= 0 if none
	 */
	private function getRetainedWarranty(stdClass $obj)
	{
		$invoice = new Facture($this->db);
		if ((int) $obj->type == Facture::TYPE_SITUATION && getDolGlobalString('INVOICE_RETAINED_WARRANTY_LIMITED_TO_FINAL_SITUATION')) {
			$invoice->fetch((int) $obj->rowid);	// The warranty of a final situation depends on the previous ones: one fetch per such invoice
		} else {
			$invoice->total_ttc = (float) $obj->total_ttc;
			$invoice->retained_warranty = (float) $obj->retained_warranty;
		}

		return (float) $invoice->getRetainedWarrantyAmount();
	}

	/**
	 * Tell if the customer of an invoice is a company, by the rules of the core (Societe::isACompany()): only companies owe late penalties
	 *
	 * @param	stdClass	$obj	Invoice as read by getInvoices(): typent_code, tva_intra and the professional ids of the customer
	 * @return	bool				True if a company
	 */
	private function isACompany(stdClass $obj)
	{
		$soc = new Societe($this->db);
		$soc->typent_code = (string) $obj->typent_code;
		$soc->tva_intra = (string) $obj->tva_intra;
		$soc->euid = (string) $obj->euid;
		foreach (array('idprof1' => 'siren', 'idprof2' => 'siret', 'idprof3' => 'ape', 'idprof4' => 'idprof4', 'idprof5' => 'idprof5', 'idprof6' => 'idprof6') as $property => $field) {
			$soc->$property = (string) $obj->$field;
		}

		return $soc->isACompany() > 0;
	}

	/**
	 * Late penalties and fixed recovery indemnity of an invoice at a date, between companies (article L441-10 of the French commercial code):
	 * rest to pay x annual rate x days late / 365, and the indemnity once per late invoice. Nothing if the rates are not set up.
	 *
	 * @param	stdClass	$row	Invoice as returned by getInvoices()
	 * @param	int			$now	Date of the computation
	 * @return	array{days:int,penalties:float,indemnity:float}	Days late, penalties and indemnity
	 */
	public function getPenalties(stdClass $row, $now)
	{
		$days = $this->daysLate($row->refdate, $now);
		$result = array('days' => $days, 'penalties' => 0.0, 'indemnity' => 0.0);
		if ($days > 0 && $row->penaltysubject && empty($row->penaltyinvoice)) {	// Once invoiced, the penalties are asked by their own invoice
			$penalties = 0.0;
			$parts = !empty($row->installments) ? $row->installments : ($row->parts ?? array());
			foreach ($parts ?: array(array($row->refdate, $row->remain)) as $part) {	// Schedule or retained warranty: each amount from its own date
				$penalties += $part[1] * $this->getSetupNumber('DUNNING_PENALTY_RATE') / 100 * $this->daysLate($part[0], $now) / 365;
			}
			$result['penalties'] = (float) price2num($penalties, 'MT');
			$result['indemnity'] = (float) price2num($this->getSetupNumber('DUNNING_FIXED_INDEMNITY'), 'MT');
		}

		return $result;
	}

	/**
	 * Number of the setup typed with a comma or a dot as decimal separator: read the same whatever the language of the reader (a job, a user)
	 *
	 * @param	string	$name	Name of the constant
	 * @return	float			Value, 0 if empty
	 */
	private function getSetupNumber($name)
	{
		return (float) str_replace(array(' ', ','), array('', '.'), getDolGlobalString($name));
	}

	/**
	 * Tell if a user can send reminders: the right of the module and, with the advanced permissions, the right to send invoices by email
	 *
	 * @param	User	$user	User
	 * @return	bool			True if allowed
	 */
	public function canSend(User $user)
	{
		return $user->hasRight('dunning', 'read') && $user->hasRight('dunning', 'write') && $user->hasRight('facture', 'lire') && $user->socid <= 0
			&& (!getDolGlobalString('MAIN_USE_ADVANCED_PERMS') || $user->hasRight('facture', 'invoice_advance', 'send'));
	}

	/**
	 * Invoices sent in the same email as one invoice at its next level: the due invoices of its customer at this level if the level is per customer
	 *
	 * @param	User		$user	User reading
	 * @param	stdClass	$row	Invoice as returned by getInvoices(), with a next level
	 * @return	array<int,stdClass>|int<-1,-1>	Invoices by id, -1 if error
	 */
	public function getEmailGroup(User $user, stdClass $row)
	{
		if (!$row->next->percustomer) {
			return array($row->id => $row);
		}
		$rows = $this->getInvoices($user, dol_now(), array($row->socid));
		if (!is_array($rows)) {
			return -1;
		}
		foreach ($rows as $id => $other) {
			if (!$other->due || $other->next->rowid != $row->next->rowid || $other->currency != $row->currency) {
				unset($rows[$id]);
			}
		}

		$rows = array($row->id => $row) + $rows;
		$recipients = $this->getRecipients($rows);
		if (!is_array($recipients)) {
			return -1;
		}
		foreach ($rows as $id => $other) {
			if (array_diff($recipients[$id], $recipients[$row->id]) || array_diff($recipients[$row->id], $recipients[$id])) {
				unset($rows[$id]);
			}
		}

		return $rows;
	}

	/**
	 * Invoices a mass action of the list sends: the due ones, never a level set to be sent by hand (a formal notice is sent one by one).
	 * A level reached before the first run of the job, not set by hand, goes: it is the decision of the user who selects the customers.
	 *
	 * @param	array<int,stdClass>	$rows	Invoices as returned by getInvoices()
	 * @return	array<int,stdClass>			Invoices to send, by id
	 */
	public function getMassSendable(array $rows)
	{
		foreach ($rows as $id => $row) {
			if (!$row->due || !empty($row->next->byhand)) {
				unset($rows[$id]);
			}
		}

		return $rows;
	}

	/**
	 * Send the next level of invoices: one email per invoice, or per customer and level if the level asks for it (or $forcegroup).
	 * An event is recorded on each invoice of an email sent.
	 *
	 * @param	User				$user		User sending
	 * @param	array<int,stdClass>	$rows		Invoices with a next level, as returned by getInvoices()
	 * @param	int					$forcegroup	1 = one email per customer and level whatever the level
	 * @param	int					$now			Date of the run, now if 0
	 * @param	bool				$automatic	True for the scheduled job
	 * @return	int					Number of emails not sent (see errors), 0 if all sent, -1 if not allowed
	 */
	public function send(User $user, array $rows, $forcegroup = 0, $now = 0, $automatic = false)
	{
		global $langs;

		$langs->loadLangs(array('mails', 'bills', 'dunning@dunning'));
		$this->error = '';
		if (!$this->canSend($user)) {
			$this->error = $langs->trans('NotEnoughPermissions');
			return -1;
		}
		if ($this->isCoreJobEnabled()) {	// The same guard as the job: the reminders of the core would also go
			$this->error = ($this->error ?: $langs->trans('DunningCoreJobEnabled', $langs->transnoentitiesnoconv('SendEmailsRemindersOnInvoiceDueDate')));
			return -1;
		}
		$recipients = $this->getRecipients($rows);
		if (!is_array($recipients)) {
			return -1;
		}
		$groups = array();
		foreach ($rows as $row) {
			$to = $recipients[$row->id];
			sort($to);	// One email per currency and per recipients: a contact only gets the invoices it receives
			$groups[($row->next->percustomer || $forcegroup) ? $row->socid.'_'.$row->next->rowid.'_'.$row->currency.'_'.implode(',', $to) : 'i'.$row->id][] = $row;
		}

		$this->output = '';
		$this->errors = array();
		$this->warnings = array();
		$this->missingfiles = array();
		$nbemails = 0;
		$nbinvoices = 0;
		foreach ($groups as $group) {	// Its queries (events read again, fetch, events recorded) are bounded by the emails of the day
			$nb = $this->sendGroup($user, $group, $recipients, $now ?: dol_now(), $automatic);
			if ($nb > 0) {
				$nbemails++;
				$nbinvoices += $nb;
			}
		}
		$this->output = $langs->trans('DunningEmailsSent', $nbemails, $nbinvoices).$this->output;

		return count($this->errors);
	}

	/**
	 * Send one email of reminder, then record an event on each of its invoices (like the reminder job of the core)
	 *
	 * @param	User					$user			User sending
	 * @param	stdClass[]				$group			Invoices of the email, of one customer and one level, the oldest first
	 * @param	array<int,string[]>		$recipients		Emails by id of invoice
	 * @param	int						$now				Date of this run
	 * @param	bool					$automatic		True for the scheduled job
	 * @return	int						Number of invoices of the email sent, 0 if not sent (error added to errors, or level already sent)
	 */
	private function sendGroup(User $user, array $group, array $recipients, $now, $automatic)
	{
		global $conf, $langs;

		$selected = $group[0];
		// Read the current balances, exclusions, payment promises and level history again immediately before sending.
		$fresh = $this->getInvoices($user, $now, array($selected->socid), 0, count($group) == 1 ? $selected->id : 0);
		if (!is_array($fresh)) {
			$this->errors[] = implode(', ', array_column($group, 'ref')).': '.$this->error;
			return 0;
		}
		$tosend = array();
		foreach ($group as $row) {
			$current = $fresh[$row->id] ?? null;
			if (!$current || !$current->due || !$current->next || $current->next->rowid != $row->next->rowid
				|| $current->installment !== $row->installment || $current->currency !== $row->currency
				|| $current->remain != $row->remain || $current->mc_remain != $row->mc_remain
				|| $current->next->percustomer != $row->next->percustomer || $current->next->byhand != $row->next->byhand
				|| $current->next->joinnotice != $row->next->joinnotice || $current->next->fk_email_template != $row->next->fk_email_template || ($automatic && !$current->auto)) {
				$this->warnings[] = dolPrintLabel($row->ref.': '.$langs->transnoentitiesnoconv('DunningStateChanged'));
				continue;
			}
			$tosend[] = $current;
		}
		if (empty($tosend)) {
			return 0;
		}
		$currentrecipients = $this->getRecipients($tosend);
		if (!is_array($currentrecipients)) {
			$this->errors[] = implode(', ', array_column($tosend, 'ref')).': '.$this->error;
			return 0;
		}
		$group = array();
		foreach ($tosend as $row) {
			if (array_diff($recipients[$row->id], $currentrecipients[$row->id]) || array_diff($currentrecipients[$row->id], $recipients[$row->id])) {
				$this->warnings[] = dolPrintLabel($row->ref.': '.$langs->transnoentitiesnoconv('DunningStateChanged'));
				continue;
			}
			$group[] = $row;
		}
		if (empty($group)) {
			return 0;
		}
		$level = $group[0]->next;
		$sentcode = self::CODE_PREFIX.$level->rowid.self::CODE_SENT_SUFFIX;
		$first = $group[0];
		$refs = implode(', ', array_column($group, 'ref'));

		$invoice = new Facture($this->db);
		if ($invoice->fetch($first->id) <= 0) {
			$this->errors[] = $refs.': '.$invoice->error;
			return 0;
		}
		$invoice->fetch_thirdparty();

		$outputlangs = $langs;
		if ($first->default_lang) {
			$outputlangs = new Translate('', $conf);
			$outputlangs->setDefaultLang($first->default_lang);
			$outputlangs->loadLangs(array('main', 'bills', 'dunning@dunning'));
		}

		// A customer without language gets the template of the level, not the language of the reader (a job runs in the default language)
		$tpl = $this->getTemplate($level, $outputlangs, $user, (bool) $first->default_lang);
		if (!is_object($tpl)) {
			$langs->load('errors');
			$label = $level->template_label;
			if ($label === '') {
				// The template may have been deleted after selection; keep its former label for the error only.
				$label = ($selected->next->fk_email_template == $level->fk_email_template && $selected->next->template_label !== '') ? $selected->next->template_label : (string) $level->fk_email_template;
			}
			$this->errors[] = $refs.': '.dolPrintLabel($langs->transnoentitiesnoconv('ErrorFailedToFindEmailTemplate', $label));
			return 0;
		}
		if (!$first->default_lang && !empty($tpl->lang) && $tpl->lang != $outputlangs->defaultlang) {	// The table of the invoices in the language of the template
			$outputlangs = new Translate('', $conf);
			$outputlangs->setDefaultLang($tpl->lang);
			$outputlangs->loadLangs(array('main', 'bills', 'dunning@dunning'));
		}
		$to = array();
		foreach ($group as $row) {
			$to = array_merge($to, $recipients[$row->id]);
		}
		$to = implode(',', array_unique($to));
		if (empty($to)) {	// A warning, not an error of the job every day: the customer is reminded once it has an email
			$this->warnings[] = $refs.': '.dolPrintLabel($langs->transnoentitiesnoconv('NoRecipientEmail', $first->socname));
			return 0;
		}
		$from = ($tpl->email_from ?: getDolGlobalString('MAIN_MAIL_EMAIL_FROM'));
		if (empty($from)) {
			$langs->load('errors');
			$this->errors[] = $refs.': '.$langs->trans('ErrorSetupOfEmailsNotComplete');
			return 0;
		}

		$subst = getCommonSubstitutionArray($outputlangs, 0, null, $invoice);
		complete_substitutions_array($subst, $outputlangs, $invoice);
		if (count($group) > 1) {	// Amounts and dates of one invoice are blank, the payment links are in __DUNNING_INVOICES__
			$subst = array_merge($subst, array_fill_keys(array_keys(getCommonSubstitutionArray($outputlangs, 0, null, $invoice, array('objectamount'))), ''));
			$subst['__REF__'] = $refs;
			$subst['__REF_CLIENT__'] = '';
			$subst['__ID__'] = implode(', ', array_column($group, 'id'));
			$subst['__ONLINE_PAYMENT_URL__'] = '';
			$subst['__ONLINE_PAYMENT_TEXT_AND_URL__'] = '';
		}
		$subst = array_merge($subst, $this->getSubstitutions($group, $level, $outputlangs, dol_now()));
		$content = $outputlangs->transnoentitiesnoconv($tpl->content);
		if (!dol_textishtml($content)) {	// The email is sent as HTML: keep the lines of a text template
			$content = dol_htmlentitiesbr($content);
		}
		$content = make_substitutions($content, $subst, $outputlangs, 1);
		$topic = make_substitutions($tpl->topic ?: $outputlangs->transnoentitiesnoconv('InformationMessage'), $subst, $outputlangs, 1);

		$files = array();
		$mimes = array();
		$names = array();
		$missing = array();
		if ($tpl->joinfiles) {
			foreach ($group as $row) {
				$file = DOL_DATA_ROOT.'/'.$row->last_main_doc;
				if ($row->last_main_doc && dol_is_file($file)) {
					$files[] = $file;
					$mimes[] = dol_mimetype($file);
					$names[] = dol_basename($file);
				} else {
					$langs->load('errors');
					$missing[] = $row->ref.': '.dolPrintLabel($langs->transnoentitiesnoconv('DunningErrorNoPdf', $row->last_main_doc));
				}
			}
		}

		if ($level->joinnotice) {	// The formal notice (1) or the statement of account (2) of the customer, generated now
			dol_include_once('/dunning/core/modules/societe/doc/pdf_dunningnotice.modules.php');
			dol_include_once('/dunning/core/modules/societe/doc/pdf_dunningstatement.modules.php');
			$notice = ($level->joinnotice == 2 ? new pdf_dunningstatement($this->db) : new pdf_dunningnotice($this->db));
			if ($level->joinnotice == 2) {
				// A full statement must not disclose invoices to a contact selected for another invoice only.
				$statementrows = $this->getInvoices($user, $now, array($first->socid), 0, 0, true);
				if (!is_array($statementrows)) {
					$this->errors[] = $refs.': '.$this->error;
					return 0;
				}
				foreach ($statementrows as $row) {
					$row->next = $level;	// Resolve every statement invoice for the contact type configured for this email.
				}
				$statementrecipients = $this->getRecipients($statementrows);
				if (!is_array($statementrecipients)) {
					$this->errors[] = $refs.': '.$this->error;
					return 0;
				}
				foreach ($statementrecipients as $addresses) {
					if (array_diff($addresses, $recipients[$first->id]) || array_diff($recipients[$first->id], $addresses)) {
						$this->errors[] = dolPrintLabel($refs.': '.$langs->transnoentitiesnoconv('DunningStatementRecipientMismatch'));
						return 0;
					}
				}
				$notice->rows = $statementrows;
			} else {
				$notice->rows = $group;
			}
			$thirdparty = $invoice->thirdparty;
			'@phan-var-force Societe $thirdparty';
			if ($notice->write_file($thirdparty, $outputlangs) <= 0) {
				$this->errors[] = $refs.': '.$notice->error;
				return 0;
			}
			$files[] = $notice->result['fullpath'];
			$mimes[] = 'application/pdf';
			$names[] = dol_basename($notice->result['fullpath']);
		}

		$errorsto = getDolGlobalString('MAIN_MAIL_ERRORS_TO');
		$trackid = (count($group) > 1 ? 'thi'.$first->socid : 'inv'.$first->id);
		$mail = new CMailFile($topic, $to, $from, $content, $files, $mimes, $names, $tpl->email_tocc, $tpl->email_tobcc, 0, 1, $errorsto, '', $trackid, '', 'standard');

		if (!$mail->sendfile()) {
			$this->errors[] = $refs.': '.$mail->error;
			dol_syslog(__METHOD__.' '.$refs.' '.$mail->error, LOG_WARNING);
			return 0;
		}

		$this->warnings = array_merge($this->warnings, $missing);	// Said once the email is sent
		$this->missingfiles = array_merge($this->missingfiles, $missing);
		// Then the memory of the reminder: one event per invoice of the email, each on its own (one that fails does not cancel the others)
		foreach ($group as $row) {
			$event = new ActionComm($this->db);
			$event->type_code = 'AC_OTH_AUTO';
			$event->code = $sentcode;
			$event->label = $langs->transnoentities('DunningEventLabel', $level->label);
			$event->extraparams = ($row->installment !== '' ? array('installment' => $row->installment) : null);	// Encoded by ActionComm::create()
			$event->note_private = $content;
			$event->socid = $row->socid;
			$event->fk_project = $row->fk_projet;
			$event->elementtype = 'invoice';
			$event->elementid = $row->id;
			$event->datep = dol_now();
			$event->datef = $event->datep;
			$event->percentage = -1;
			$event->authorid = $user->id;
			$event->userownerid = $user->id;
			$event->email_msgid = $mail->msgid;
			$event->email_subject = dol_trunc($topic, 250, 'right', 'UTF-8', 1);	// varchar(255)
			$event->email_from = $from;
			$event->email_to = dol_trunc($to, 250, 'right', 'UTF-8', 1);
			$event->errors_to = $errorsto;
			if ($event->create($user) < 0) {
				$this->errors[] = $row->ref.': '.dolPrintLabel($langs->transnoentitiesnoconv('DunningErrorNotRecorded', $event->error));
				dol_syslog(__METHOD__.' '.$row->ref.' sent but not recorded: '.$event->error, LOG_ERR);
			}
		}

		return count($group);
	}

	/**
	 * Record a payment promise on invoices: no reminder up to the promised day, then the next level
	 *
	 * @param	User				$user	User recording
	 * @param	array<int,stdClass>	$rows	Invoices as returned by getInvoices()
	 * @param	int					$date	Promised day
	 * @param	string				$note	Note of the promise
	 * @param	float				$amount	Amount promised for one invoice, 0 if none: the promise is then kept or not by the payments
	 * @return	int					Number of events created, <0 if KO
	 */
	public function addPromise(User $user, array $rows, $date, $note, $amount = 0.0)
	{
		global $langs;

		$langs->load('dunning@dunning');
		if (!$user->hasRight('dunning', 'write')) {
			$this->error = $langs->trans('NotEnoughPermissions');
			return -1;
		}
		if (!$date || dol_get_first_hour((int) $date) < dol_get_first_hour(dol_now())) {	// No date, or a day before today
			$langs->load('errors');
			$this->error = $langs->trans('ErrorDateMustBeInFuture');
			return -1;
		}
		$this->db->begin();
		foreach ($rows as $row) {	// Bounded by the invoices of the customers selected on one page
			$event = new ActionComm($this->db);
			$event->type_code = 'AC_OTH';
			$event->code = self::CODE_PROMISE;
			$event->label = $langs->transnoentities('DunningPromiseLabel', dol_print_date($date, 'day'));
			$event->note_private = $note;
			if ($amount > 0) {
				$event->extraparams = array('amount' => (string) price2num($amount, 'MT'));
			}
			$event->datep = $date;
			$event->datef = $date;
			$event->fulldayevent = 1;
			$event->percentage = -1;
			$event->socid = $row->socid;
			$event->elementtype = 'invoice';
			$event->elementid = $row->id;
			$event->authorid = $user->id;
			$event->userownerid = $user->id;
			if ($event->create($user) < 0) {
				$this->db->rollback();
				$this->error = $event->error;
				return -1;
			}
		}
		$this->db->commit();

		return count($rows);
	}

	/**
	 * Record a reminder sent outside the module (by hand, by phone, by post): the same memory as a reminder sent, without email.
	 * The reminders then go on from the next level. Without level, a phone call to the customer: in the history, the level does not change.
	 *
	 * @param	User		$user		User recording
	 * @param	stdClass	$row		Invoice as returned by getInvoices()
	 * @param	int			$levelid	Rowid of the level sent, 0 for a phone call
	 * @param	int			$date		Day it was sent, today or before
	 * @param	string		$note		Note of the event, what was said
	 * @return	int			1 if recorded, 0 if this level is already recorded for the invoice, <0 if KO
	 */
	public function recordReminder(User $user, stdClass $row, $levelid, $date, $note = '')
	{
		global $langs;

		$langs->loadLangs(array('dunning@dunning', 'commercial'));
		if (!$user->hasRight('dunning', 'write')) {
			$this->error = $langs->trans('NotEnoughPermissions');
			return -1;
		}
		if (!$date || dol_get_first_hour((int) $date) > dol_get_first_hour(dol_now())) {	// No date, or a day after today
			$langs->load('errors');
			$this->error = $langs->trans('ErrorDateMustBeBeforeToday');
			return -1;
		}
		$event = new ActionComm($this->db);
		$event->type_code = 'AC_TEL';
		$event->code = self::CODE_CALL;
		$event->label = $langs->transnoentities('ActionAC_TEL').($note !== '' ? ' - '.$note : '');	// Cut by ActionComm::create(), the whole note below
		if ($levelid) {
			$levels = $this->fetchLevels();
			if (!is_array($levels)) {
				return -1;
			}
			if (!isset($levels[$levelid])) {
				$this->error = $langs->trans('ErrorRecordNotFound');
				return -1;
			}
			$event->type_code = 'AC_OTH_AUTO';
			$event->code = self::CODE_PREFIX.((int) $levelid).self::CODE_SENT_SUFFIX;
			$event->label = $langs->transnoentities('DunningRecordedLabel', $levels[$levelid]->label);
			$events = $this->getEvents(array($row->id));
			if (!is_array($events)) {
				return -1;
			}
			foreach ($events as $sent) {
				if ($sent->code == $event->code && $this->isSameInstallment($sent, $row->installment)) {
					return 0;
				}
			}
			$event->extraparams = ($row->installment !== '' ? array('installment' => $row->installment) : null);	// Encoded by ActionComm::create()
		}
		$event->note_private = $note;
		$event->socid = $row->socid;
		$event->fk_project = $row->fk_projet;
		$event->elementtype = 'invoice';
		$event->elementid = $row->id;
		$event->datep = (int) $date;
		$event->datef = $event->datep;
		$event->percentage = -1;
		$event->authorid = $user->id;
		$event->userownerid = $user->id;
		if ($event->create($user) < 0) {
			$this->error = $event->error;
			return -1;
		}

		return 1;
	}

	/**
	 * Stop the reminders of thirdparties: add them to the excluded customer category of the setup
	 *
	 * @param	User	$user		User excluding
	 * @param	int[]	$socids		Ids of thirdparties
	 * @return	int		Number of thirdparties excluded, 0 if no category is set up, <0 if KO
	 */
	public function excludeThirdparties(User $user, array $socids)
	{
		global $langs;

		if (!$user->hasRight('dunning', 'write') || !$user->hasRight('societe', 'creer')) {
			$this->error = $langs->trans('NotEnoughPermissions');
			return -1;
		}
		if (!isModEnabled('category') || getDolGlobalInt('DUNNING_EXCLUDED_CATEGORY') <= 0) {
			return 0;
		}
		$category = new Categorie($this->db);
		if ($category->fetch(getDolGlobalInt('DUNNING_EXCLUDED_CATEGORY')) <= 0) {
			$this->error = $category->error;
			return -1;
		}
		$socids = array_unique(array_map('intval', $socids));
		if (empty($socids)) {
			return 0;
		}
		// The customers already excluded are skipped before the unique key, whose error would abort the transaction with PostgreSQL
		$sql = "SELECT fk_soc FROM ".$this->db->prefix()."categorie_societe WHERE fk_categorie = ".((int) $category->id);
		$sql .= " AND fk_soc IN (".$this->db->sanitize(implode(',', $socids)).")";
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		$excluded = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$excluded[] = (int) $obj->fk_soc;
		}
		$langs->load('dunning@dunning');
		foreach (array_diff($socids, $excluded) as $socid) {	// Bounded by the customers selected on one page
			$soc = new Societe($this->db);
			$soc->id = $socid;	// add_type() only needs the id
			if ($category->add_type($soc, Categorie::TYPE_CUSTOMER) < 0) {
				$this->error = $category->error;
				return -1;
			}
			$event = new ActionComm($this->db);	// A trace on the customer: who excluded it, when, by which tag
			$event->type_code = 'AC_OTH_AUTO';
			$event->code = self::CODE_EXCLUDED;
			$event->label = $langs->transnoentities('DunningExcludedEvent', $category->label);
			$event->socid = $socid;
			$event->elementtype = 'societe';
			$event->elementid = $socid;
			$event->datep = dol_now();
			$event->datef = $event->datep;
			$event->percentage = -1;
			$event->authorid = $user->id;
			$event->userownerid = $user->id;
			if ($event->create($user) < 0) {
				$this->error = $event->error;
				return -1;
			}
		}

		return count($socids);
	}

	/**
	 * Create a draft invoice of the late penalties and the recovery indemnity of an invoice, once: an event on the invoice keeps its id.
	 * The invoice of origin is not changed (a validated invoice can not be), the user checks and validates the new one.
	 *
	 * @param	User		$user	User creating
	 * @param	stdClass	$row	Invoice as returned by getInvoices()
	 * @return	int					Id of the penalty invoice, <0 if KO
	 */
	public function createPenaltyInvoice(User $user, stdClass $row)
	{
		global $langs;

		$langs->loadLangs(array('bills', 'dunning@dunning'));
		if (!$user->hasRight('dunning', 'write') || !$user->hasRight('facture', 'creer')) {
			$this->error = $langs->trans('NotEnoughPermissions');
			return -1;
		}
		$now = dol_now();
		if (!$this->db->begin()) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		// Serialize penalty creation for the same invoice and re-read its current payment and penalty state.
		$sql = "SELECT rowid FROM ".$this->db->prefix()."facture WHERE rowid = ".((int) $row->id);
		$sql .= " AND entity IN (".getEntity('invoice', 0).") FOR UPDATE";
		$resql = $this->db->query($sql);
		if (!$resql || !$this->db->num_rows($resql)) {
			$this->error = ($resql ? $langs->trans('ErrorRecordNotFound') : $this->db->lasterror());
			$this->db->rollback();
			return -1;
		}
		$fresh = $this->getInvoices($user, $now, array($row->socid), 0, $row->id);
		if (!is_array($fresh) || !isset($fresh[$row->id])) {
			$this->error = (is_array($fresh) ? $langs->trans('DunningNoPenalty') : $this->error);
			$this->db->rollback();
			return -1;
		}
		$row = $fresh[$row->id];
		$amounts = $this->getPenalties($row, $now);
		if ($row->penaltyinvoice || $amounts['penalties'] + $amounts['indemnity'] <= 0) {
			$this->error = $langs->trans($row->penaltyinvoice ? 'DunningPenaltyInvoiceExists' : 'DunningNoPenalty');
			$this->db->rollback();
			return -1;
		}

		$invoice = new Facture($this->db);
		$invoice->socid = $row->socid;
		$invoice->date = $now;
		$invoice->fk_project = $row->fk_projet;
		$invoice->linked_objects = array('facture' => $row->id);
		$id = $invoice->create($user);
		$lines = array(
			array($langs->transnoentities('DunningPenaltyLine', $row->ref, (string) $amounts['days'], price($this->getSetupNumber('DUNNING_PENALTY_RATE'))), $amounts['penalties']),
			array($langs->transnoentities('DunningIndemnityLine', $row->ref), $amounts['indemnity']),
		);
		foreach ($lines as $line) {	// Service lines without VAT: late penalties and recovery indemnity are out of its scope
			if ($id > 0 && $line[1] > 0 && $invoice->addline($line[0], $line[1], 1, 0, 0, 0, 0, 0, '', '', 0, 0, 0, 'HT', 0, 1) < 0) {
				$id = -1;
			}
		}
		if ($id > 0) {
			$event = new ActionComm($this->db);
			$event->type_code = 'AC_OTH_AUTO';
			$event->code = self::CODE_PENALTY_INVOICE;
			$event->label = $langs->transnoentities('DunningPenaltyInvoiceEvent', $invoice->ref);
			$event->extraparams = array('invoice' => (string) $id);
			$event->socid = $row->socid;
			$event->elementtype = 'invoice';
			$event->elementid = $row->id;
			$event->datep = $now;
			$event->datef = $now;
			$event->percentage = -1;
			$event->authorid = $user->id;
			$event->userownerid = $user->id;
			$id = ($event->create($user) > 0 ? $id : -1);
		}
		if ($id <= 0) {
			$this->error = ($invoice->error ?: $this->db->lasterror());
			$this->db->rollback();
			return -1;
		}
		$this->db->commit();

		return $id;
	}

	/**
	 * Email templates of the module, localized versions with the same label: the module sends the version in the language of the customer
	 *
	 * @return array<array{0:string,1:string,2:int,3:string,4:string}>	Label, language, position, topic and content of each template
	 */
	private function getDefaultTemplates()
	{
		return array(
			array('Relances - 1 Courtoisie / Courtesy', 'fr_FR', 10, 'Rappel : facture(s) bientôt à échéance',
				'Bonjour,<br><br>Pour rappel, la ou les factures suivantes arrivent bientôt à échéance :<br>__DUNNING_INVOICES__<br>Total restant à payer : __DUNNING_TOTAL_REMAIN__.<br><br>Si votre règlement est déjà parti, merci de ne pas tenir compte de ce message.<br><br>Cordialement,<br>__MYCOMPANY_NAME__'),
			array('Relances - 1 Courtoisie / Courtesy', 'en_US', 10, 'Reminder: invoice(s) due soon',
				'Hello,<br><br>As a reminder, the following invoice(s) will soon be due:<br>__DUNNING_INVOICES__<br>Total remaining to pay: __DUNNING_TOTAL_REMAIN__.<br><br>If you have already paid, please ignore this message.<br><br>Best regards,<br>__MYCOMPANY_NAME__'),
			array('Relances - 1 Courtoisie / Courtesy', 'de_DE', 10, 'Zahlungserinnerung: bald fällige Rechnung(en)',
				'Guten Tag,<br><br>wir möchten Sie daran erinnern, dass die folgenden Rechnungen in Kürze fällig werden:<br>__DUNNING_INVOICES__<br>Offener Gesamtbetrag: __DUNNING_TOTAL_REMAIN__.<br><br>Sollten Sie die Zahlung bereits veranlasst haben, betrachten Sie diese Nachricht bitte als gegenstandslos.<br><br>Mit freundlichen Grüßen<br>__MYCOMPANY_NAME__'),
			array('Relances - 2 Relance / Reminder', 'fr_FR', 20, 'Relance : factures impayées (__DUNNING_TOTAL_REMAIN__)',
				'Bonjour,<br><br>Sauf erreur de notre part, les factures suivantes restent impayées à ce jour :<br>__DUNNING_INVOICES__<br>Total restant dû : __DUNNING_TOTAL_REMAIN__.<br><br>Merci de procéder à leur règlement dans les meilleurs délais, ou de nous indiquer la date à laquelle il interviendra. Si votre règlement est déjà parti, merci de ne pas tenir compte de ce message.<br>__DUNNING_PENALTIES_TEXT__<br><br>Cordialement,<br>__MYCOMPANY_NAME__'),
			array('Relances - 2 Relance / Reminder', 'en_US', 20, 'Reminder: unpaid invoices (__DUNNING_TOTAL_REMAIN__)',
				'Hello,<br><br>Unless we are mistaken, the following invoices are still unpaid:<br>__DUNNING_INVOICES__<br>Total remaining due: __DUNNING_TOTAL_REMAIN__.<br><br>Please pay them as soon as possible, or let us know when you will. If you have already paid, please ignore this message.<br>__DUNNING_PENALTIES_TEXT__<br><br>Best regards,<br>__MYCOMPANY_NAME__'),
			array('Relances - 2 Relance / Reminder', 'de_DE', 20, 'Mahnung: offene Rechnungen (__DUNNING_TOTAL_REMAIN__)',
				'Guten Tag,<br><br>soweit uns bekannt ist, sind die folgenden Rechnungen noch offen:<br>__DUNNING_INVOICES__<br>Offener Gesamtbetrag: __DUNNING_TOTAL_REMAIN__.<br><br>Bitte begleichen Sie die offenen Beträge so bald wie möglich oder teilen Sie uns mit, wann wir mit Ihrer Zahlung rechnen können. Sollten Sie die Zahlung bereits veranlasst haben, betrachten Sie diese Nachricht bitte als gegenstandslos.<br>__DUNNING_PENALTIES_TEXT__<br><br>Mit freundlichen Grüßen<br>__MYCOMPANY_NAME__'),
			array('Relances - 3 Mise en demeure / Formal notice', 'fr_FR', 30, 'Mise en demeure de payer : __DUNNING_TOTAL_WITH_PENALTIES__',
				'Madame, Monsieur,<br><br>À ce jour, les factures suivantes restent impayées :<br>__DUNNING_INVOICES__<br>Total restant dû : __DUNNING_TOTAL_REMAIN__.<br>__DUNNING_PENALTIES_TEXT__<br><br>Par la présente, nous vous mettons en demeure de régler la somme de __DUNNING_TOTAL_WITH_PENALTIES__ sous huit jours. À défaut, nous serons contraints d\'engager une procédure de recouvrement.<br><br>Veuillez agréer, Madame, Monsieur, nos salutations distinguées.<br>__MYCOMPANY_NAME__'),
			array('Relances - 3 Mise en demeure / Formal notice', 'en_US', 30, 'Formal notice to pay: __DUNNING_TOTAL_WITH_PENALTIES__',
				'Dear Sir or Madam,<br><br>To date, the following invoices are still unpaid:<br>__DUNNING_INVOICES__<br>Total remaining due: __DUNNING_TOTAL_REMAIN__.<br>__DUNNING_PENALTIES_TEXT__<br><br>We hereby give you formal notice to pay the sum of __DUNNING_TOTAL_WITH_PENALTIES__ within eight days. Failing that, we will have to start a debt recovery procedure.<br><br>Yours faithfully,<br>__MYCOMPANY_NAME__'),
			array('Relances - 3 Mise en demeure / Formal notice', 'de_DE', 30, 'Letzte Mahnung: __DUNNING_TOTAL_WITH_PENALTIES__',
				'Sehr geehrte Damen und Herren,<br><br>bis heute sind die folgenden Rechnungen noch offen:<br>__DUNNING_INVOICES__<br>Offener Gesamtbetrag: __DUNNING_TOTAL_REMAIN__.<br>__DUNNING_PENALTIES_TEXT__<br><br>Hiermit fordern wir Sie förmlich auf, den Betrag von __DUNNING_TOTAL_WITH_PENALTIES__ innerhalb von acht Tagen zu begleichen. Sollte bis dahin kein Zahlungseingang erfolgen, sehen wir uns gezwungen, ein Beitreibungsverfahren einzuleiten.<br><br>Mit freundlichen Grüßen<br>__MYCOMPANY_NAME__'),
		);
	}

	/**
	 * Texts of the templates of 1.5.0 changed since: replaced by the new ones when the user did not change them
	 *
	 * @return array<array{0:string,1:string,2:string,3:string}>	Label, language, field (topic or content) and text of 1.5.0
	 */
	private function getOldTemplateTexts()
	{
		return array(
			array('Relances - 1 Courtoisie / Courtesy', 'fr_FR', 'content', 'Bonjour,<br><br>Pour rappel, la ou les factures suivantes arrivent bientôt à échéance :<br>__DUNNING_INVOICES__<br>Total restant à payer : __DUNNING_TOTAL_REMAIN__. Vous pouvez régler en ligne depuis les liens du tableau.<br><br>Si votre règlement est déjà parti, merci de ne pas tenir compte de ce message.<br><br>Cordialement,<br>__MYCOMPANY_NAME__'),
			array('Relances - 1 Courtoisie / Courtesy', 'en_US', 'content', 'Hello,<br><br>As a reminder, the following invoice(s) will soon be due:<br>__DUNNING_INVOICES__<br>Total remaining to pay: __DUNNING_TOTAL_REMAIN__. You can pay online from the links of the table.<br><br>If you have already paid, please ignore this message.<br><br>Best regards,<br>__MYCOMPANY_NAME__'),
			array('Relances - 3 Mise en demeure / Formal notice', 'fr_FR', 'topic', 'Mise en demeure de payer : __DUNNING_TOTAL_REMAIN__'),
			array('Relances - 3 Mise en demeure / Formal notice', 'fr_FR', 'content', 'Madame, Monsieur,<br><br>Malgré nos précédentes relances, les factures suivantes restent impayées :<br>__DUNNING_INVOICES__<br>Total restant dû : __DUNNING_TOTAL_REMAIN__.<br>__DUNNING_PENALTIES_TEXT__<br><br>Par la présente, nous vous mettons en demeure de régler cette somme sous huit jours. À défaut, nous serons contraints d\'engager une procédure de recouvrement.<br><br>Veuillez agréer, Madame, Monsieur, nos salutations distinguées.<br>__MYCOMPANY_NAME__'),
			array('Relances - 3 Mise en demeure / Formal notice', 'en_US', 'topic', 'Formal notice to pay: __DUNNING_TOTAL_REMAIN__'),
			array('Relances - 3 Mise en demeure / Formal notice', 'en_US', 'content', 'Dear Sir or Madam,<br><br>Despite our previous reminders, the following invoices are still unpaid:<br>__DUNNING_INVOICES__<br>Total remaining due: __DUNNING_TOTAL_REMAIN__.<br>__DUNNING_PENALTIES_TEXT__<br><br>We hereby give you formal notice to pay this amount within eight days. Failing that, we will have to start a debt recovery procedure.<br><br>Yours faithfully,<br>__MYCOMPANY_NAME__'),
		);
	}

	/**
	 * At each activation: the templates of the module get its own type (the reminder jobs of the core no longer take them), and the texts
	 * of 1.5.0 that the user did not change get the texts of now. Bounded by the 6 texts of the module.
	 *
	 * @return	int		Number of changes, <0 if KO
	 */
	public function upgradeTemplates()
	{
		global $conf;

		$where = " WHERE entity = ".((int) $conf->entity)." AND module = 'dunning'";
		$sqls = array("UPDATE ".$this->db->prefix()."c_email_templates SET type_template = '".$this->db->escape(self::TEMPLATE_TYPE)."'".$where." AND type_template = 'facture_send'");
		$new = array();
		foreach ($this->getDefaultTemplates() as $template) {
			$new[$template[0].'|'.$template[1]] = array('topic' => $template[3], 'content' => $template[4]);
		}
		foreach ($this->getOldTemplateTexts() as $old) {
			// @phan-suppress-next-line SqlInjection	(field topic or content of getOldTemplateTexts())
			$sql = "UPDATE ".$this->db->prefix()."c_email_templates SET ".$old[2]." = '".$this->db->escape($new[$old[0].'|'.$old[1]][$old[2]])."'".$where;
			// @phan-suppress-next-line SqlInjection	(field topic or content of getOldTemplateTexts())
			$sqls[] = $sql." AND label = '".$this->db->escape($old[0])."' AND lang = '".$this->db->escape($old[1])."' AND ".$old[2]." = '".$this->db->escape($old[3])."'";
		}
		$nb = 0;
		foreach ($sqls as $sql) {
			$resql = $this->db->query($sql);
			if (!$resql) {
				$this->error = $this->db->lasterror();
				return -1;
			}
			$nb += $this->db->affected_rows($resql);
		}

		// A level of 1.5.0 on a template that is not of the module (of the core, of a user): a copy of it becomes a template of the module.
		// Bounded by the levels; at the next activation, no level is left on such a template.
		$sql = "SELECT l.rowid as levelid, t.rowid, t.label, t.lang, t.topic, t.content, t.joinfiles, t.position FROM ".$this->db->prefix()."dunning_level as l";
		$sql .= " INNER JOIN ".$this->db->prefix()."c_email_templates as t ON t.rowid = l.fk_email_template";
		$sql .= " WHERE l.entity = ".((int) $conf->entity)." AND (t.module IS NULL OR t.module <> 'dunning')";
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		$copies = array();
		$levels = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$levels[(int) $obj->levelid] = $obj;
		}
		foreach ($levels as $levelid => $obj) {
			if (!isset($copies[(int) $obj->rowid])) {
				$sql = "INSERT INTO ".$this->db->prefix()."c_email_templates (entity, module, type_template, lang, private, label, position, enabled, active, topic, joinfiles, content)";
				$sql .= " VALUES (".((int) $conf->entity).", 'dunning', '".$this->db->escape(self::TEMPLATE_TYPE)."', '".$this->db->escape((string) $obj->lang)."', 0";
				$sql .= ", '".$this->db->escape(dol_trunc((string) $obj->label, 160, 'right', 'UTF-8', 1).' (Relances '.((int) $obj->rowid).')')."', ".((int) $obj->position);
				$sql .= ", '1', 1, '".$this->db->escape((string) $obj->topic)."', ".((int) $obj->joinfiles).", '".$this->db->escape((string) $obj->content)."')";
				if (!$this->db->query($sql)) {
					$this->error = $this->db->lasterror();
					return -1;
				}
				$copies[(int) $obj->rowid] = (int) $this->db->last_insert_id($this->db->prefix().'c_email_templates');
			}
			if (!$this->db->query("UPDATE ".$this->db->prefix()."dunning_level SET fk_email_template = ".((int) $copies[(int) $obj->rowid])." WHERE rowid = ".((int) $levelid))) {
				$this->error = $this->db->lasterror();
				return -1;
			}
			$nb++;
		}

		return $nb;
	}

	/**
	 * Create the missing email templates of the module, optionally only for a new language: an existing template is kept as the user changed it.
	 * Checked by a query first, not by the error of the unique key (entity, label, lang), which PostgreSQL reports too late inside a transaction.
	 *
	 * @param	string	$lang	Language to initialize (empty = all)
	 * @return	int		Number of templates created, <0 if KO
	 */
	public function initTemplates($lang = '')
	{
		global $conf;

		$sql = "SELECT label, lang FROM ".$this->db->prefix()."c_email_templates WHERE entity = ".((int) $conf->entity);
		$sql .= " AND label LIKE '".$this->db->escape($this->db->escapeforlike('Relances - '))."%'";
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		$existing = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$existing[$obj->label.'|'.$obj->lang] = 1;
		}
		$nb = 0;
		foreach ($this->getDefaultTemplates() as $template) {	// Bounded by the default templates of the module
			if (($lang !== '' && $template[1] !== $lang) || isset($existing[$template[0].'|'.$template[1]])) {
				continue;
			}
			$sql = "INSERT INTO ".$this->db->prefix()."c_email_templates (entity, module, type_template, lang, private, label, position, enabled, active, topic, joinfiles, content)";
			$sql .= " VALUES (".((int) $conf->entity).", 'dunning', '".$this->db->escape(self::TEMPLATE_TYPE)."', '".$this->db->escape($template[1])."', 0, '".$this->db->escape($template[0])."', ".((int) $template[2]);
			$sql .= ", '1', 1, '".$this->db->escape($template[3])."', 1, '".$this->db->escape($template[4])."')";
			if (!$this->db->query($sql)) {
				$this->error = $this->db->lasterror();
				return -1;
			}
			$nb++;
		}

		return $nb;
	}

	/**
	 * Create the default levels on the first activation of the module, with the email templates of initTemplates(): nothing if a level exists
	 *
	 * @param	User	$user	Administrator enabling the module
	 * @return	int				Number of levels created, <0 if KO
	 */
	public function initDefaultLevels(User $user)
	{
		global $conf, $langs;

		$levels = $this->fetchLevels();
		if (!is_array($levels)) {
			return -1;
		}
		if (!empty($levels) || !$user->admin) {
			return 0;
		}
		$langs->load('dunning@dunning');
		$lang = (strpos((string) $langs->defaultlang, 'fr') === 0 ? 'fr_FR' : (strpos((string) $langs->defaultlang, 'de') === 0 ? 'de_DE' : 'en_US'));
		$sql = "SELECT t.rowid, t.label, (SELECT ct.rowid FROM ".$this->db->prefix()."c_type_contact as ct";
		$sql .= " WHERE ct.element = 'facture' AND ct.source = 'external' AND ct.code = 'BILLING' AND ct.active = 1) as billing";
		$sql .= " FROM ".$this->db->prefix()."c_email_templates as t";
		$sql .= " WHERE t.entity = ".((int) $conf->entity)." AND t.module = 'dunning' AND t.lang = '".$this->db->escape($lang)."'";
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		$templates = array();
		$billing = 0;
		while ($obj = $this->db->fetch_object($resql)) {
			$templates[$obj->label] = (int) $obj->rowid;
			$billing = (int) $obj->billing;
		}
		$defaults = array(
			array('Relances - 1 Courtoisie / Courtesy', -3, 'DunningDefaultLevelCourtesy', 0, 0, 0),
			array('Relances - 2 Relance / Reminder', 15, 'DunningDefaultLevelReminder', 1, 0, 0),
			array('Relances - 3 Mise en demeure / Formal notice', 30, 'DunningDefaultLevelNotice', 1, 1, 1),
		);
		$nb = 0;
		foreach ($defaults as $default) {
			if (empty($templates[$default[0]])) {	// Template deleted by the user
				continue;
			}
			$level = array('rowid' => 0, 'label' => $langs->transnoentitiesnoconv($default[2]), 'nbdays' => $default[1], 'fk_c_type_contact' => $billing,
				'percustomer' => $default[3], 'byhand' => $default[4], 'joinnotice' => $default[5], 'fk_email_template' => $templates[$default[0]], 'active' => 1);
			if ($this->saveLevel($user, $level) < 0) {
				return -1;
			}
			$nb++;
		}

		return $nb;
	}

	/**
	 * Statistics of the reminders sent between two dates, by month of the reminder and by level: reminders, invoices reminded, amount paid
	 * within 30 days after a reminder (each payment counted once, for the last reminder before it), and average days from the first reminder
	 * of an invoice to its full payment. Computed in PHP from 4 queries, the same with MySQL and PostgreSQL.
	 *
	 * @param	User	$user	User reading
	 * @param	int		$from	Start of the period
	 * @param	int		$to		End of the period
	 * @return	array{months:array<string,array{reminders:int,invoices:int,paid30:float,delay:float,closed:int}>,levels:array<int,array{label:string,reminders:int,paid30:float}>}|int<-1,-1>	Statistics, -1 if error
	 */
	public function getStatistics(User $user, $from, $to)
	{
		global $langs;

		if (!$user->hasRight('dunning', 'read') || !$user->hasRight('facture', 'lire') || $user->socid > 0) {
			$this->error = $langs->trans('NotEnoughPermissions');
			return -1;
		}
		$levels = $this->fetchLevels();
		if (!is_array($levels)) {
			return -1;
		}
		$where = " FROM ".$this->db->prefix()."actioncomm as a";
		$where .= " INNER JOIN ".$this->db->prefix()."facture as fi ON fi.rowid = a.fk_element";
		$where .= " WHERE fi.entity IN (".getEntity('invoice', 0).") AND a.entity IN (".getEntity('agenda').") AND a.elementtype = 'invoice'";
		if (!$user->hasRight('societe', 'client', 'voir')) {	// Like getInvoices(): a sales representative only counts its customers
			$where .= " AND EXISTS (SELECT sc.fk_soc FROM ".$this->db->prefix()."societe_commerciaux as sc WHERE sc.fk_soc = fi.fk_soc AND sc.fk_user = ".((int) $user->id).")";
		}
		$where .= " AND a.code LIKE '".$this->db->escape($this->db->escapeforlike(self::CODE_PREFIX).'%'.$this->db->escapeforlike(self::CODE_SENT_SUFFIX))."'";
		$where .= " AND a.datep >= '".$this->db->idate($from)."' AND a.datep <= '".$this->db->idate($to)."'";
		$queries = array(
			'reminders' => "SELECT a.fk_element as id, a.code, a.datep as date".$where." ORDER BY a.datep",
			'payments' => "SELECT pf.fk_facture as id, p.datep as date, pf.amount FROM ".$this->db->prefix()."paiement_facture as pf INNER JOIN ".$this->db->prefix()."paiement as p ON p.rowid = pf.fk_paiement WHERE pf.fk_facture IN (SELECT a.fk_element".$where.")",
			'closed' => "SELECT f.rowid as id, f.date_closing as date FROM ".$this->db->prefix()."facture as f WHERE f.paye = 1 AND f.entity IN (".getEntity('invoice').") AND f.rowid IN (SELECT a.fk_element".$where.")",
		);
		$data = array();
		foreach ($queries as $name => $sql) {	// 3 queries
			$resql = $this->db->query($sql);
			if (!$resql) {
				$this->error = $this->db->lasterror();
				return -1;
			}
			$data[$name] = array();
			while ($obj = $this->db->fetch_object($resql)) {
				$obj->id = (int) $obj->id;
				$obj->date = (int) $this->db->jdate($obj->date);
				$data[$name][] = $obj;
			}
		}

		$result = array('months' => array(), 'levels' => array());
		$byinvoice = array();
		$month = array('reminders' => 0, 'invoices' => 0, 'paid30' => 0.0, 'delay' => 0.0, 'closed' => 0);
		foreach ($data['reminders'] as $reminder) {
			$key = dol_print_date($reminder->date, '%Y-%m', 'tzserver');
			$reg = array();
			$levelid = (preg_match('/^'.self::CODE_PREFIX.'(\d+)'.self::CODE_SENT_SUFFIX.'$/', $reminder->code, $reg) ? (int) $reg[1] : 0);
			$result['months'][$key] ??= $month;
			$result['months'][$key]['reminders']++;
			$result['months'][$key]['invoices'] += (isset($byinvoice[$reminder->id]) ? 0 : 1);	// Counted in the month of its first reminder
			$result['levels'][$levelid] ??= array('label' => (isset($levels[$levelid]) ? $levels[$levelid]->label : (string) $levelid), 'reminders' => 0, 'paid30' => 0.0);
			$result['levels'][$levelid]['reminders']++;
			$byinvoice[$reminder->id][] = array($reminder->date, $key, $levelid);
		}
		foreach ($data['payments'] as $payment) {	// To the last reminder before the payment, if it is at most 30 days before
			$last = null;
			foreach ($byinvoice[$payment->id] ?? array() as $reminder) {
				$last = ($reminder[0] <= $payment->date ? $reminder : $last);
			}
			if ($last && $payment->date <= dol_time_plus_duree($last[0], 30, 'd', 0, 'tzserver')) {
				$result['months'][$last[1]]['paid30'] += (float) $payment->amount;
				$result['levels'][$last[2]]['paid30'] += (float) $payment->amount;
			}
		}
		$delays = array();
		foreach ($data['closed'] as $invoice) {	// Days from the first reminder of the invoice to its full payment
			$first = $byinvoice[$invoice->id][0];
			if ($invoice->date >= $first[0]) {
				$delays[$first[1]][] = (int) round(($invoice->date - $first[0]) / 86400);
			}
		}
		foreach ($delays as $key => $days) {
			$result['months'][$key]['delay'] = round(array_sum($days) / count($days), 1);
			$result['months'][$key]['closed'] = count($days);
		}
		ksort($result['months']);

		return $result;
	}

	/**
	 * Tell if the scheduled job of the module is enabled: else nothing is sent automatically
	 *
	 * @return	bool	True if enabled
	 */
	public function isJobEnabled()
	{
		$job = new Cronjob($this->db);

		return $job->fetch(0, 'Dunning', 'sendReminders') > 0 && $job->status == Cronjob::STATUS_ENABLED;
	}

	/**
	 * Why an invoice is not reminded, and how to remind it again
	 *
	 * @param	User		$user		User reading
	 * @param	Facture		$invoice	Invoice not returned by getInvoices()
	 * @return	array{text:string,url:string,link:string}	Reason, and the page to change it ('' if none): texts not escaped, see dolPrintLabel()
	 */
	public function getNotRemindedReason(User $user, Facture $invoice)
	{
		global $langs;

		$langs->loadLangs(array('bills', 'dunning@dunning'));
		$reason = array('text' => $langs->transnoentitiesnoconv('DunningNotReminded'), 'url' => '', 'link' => '');
		if ($invoice->status != Facture::STATUS_VALIDATED || $invoice->paye || !in_array($invoice->type, array(Facture::TYPE_STANDARD, Facture::TYPE_REPLACEMENT, Facture::TYPE_DEPOSIT, Facture::TYPE_SITUATION))) {
			return array_merge($reason, array('text' => $langs->transnoentitiesnoconv('DunningReasonNotToPay')));
		}
		if ($invoice->dispute_status == 1) {
			return array('text' => $langs->transnoentitiesnoconv('DunningReasonDispute'), 'url' => DOL_URL_ROOT.'/compta/facture/card.php?facid='.((int) $invoice->id).'&action=editdispute_status&token='.newToken(), 'link' => $langs->transnoentitiesnoconv('DunningCloseDispute'));
		}
		$rows = $this->getInvoices($user, dol_now(), array(), 0, (int) $invoice->id, true);	// As a whole: what the reminders leave out stays, marked
		$row = (is_array($rows) ? ($rows[$invoice->id] ?? null) : null);
		if (!is_array($rows)) {
			return array_merge($reason, array('text' => $this->error));
		}
		if (!$row) {
			return array_merge($reason, array('text' => $langs->transnoentitiesnoconv('DunningReasonNotToPay')));
		}
		if (!empty($row->debitinprogress)) {
			$days = $this->daysLate(dol_get_first_hour($row->debitinprogress), dol_now());
			return array('text' => $langs->transnoentitiesnoconv('DunningReasonDirectDebit', dol_print_date($row->debitinprogress, 'day'), (string) $days),
				'url' => DOL_URL_ROOT.'/compta/facture/prelevement.php?facid='.((int) $invoice->id), 'link' => $langs->transnoentitiesnoconv('DunningSeeDirectDebits'));
		}
		$category = new Categorie($this->db);
		if (getDolGlobalInt('DUNNING_EXCLUDED_CATEGORY') > 0 && $category->fetch(getDolGlobalInt('DUNNING_EXCLUDED_CATEGORY')) > 0
			&& $category->containsObject('customer', (int) $invoice->socid) > 0) {
			return array('text' => $langs->transnoentitiesnoconv('DunningReasonExcluded', $category->label), 'url' => DOL_URL_ROOT.'/societe/card.php?socid='.((int) $invoice->socid),
				'link' => $langs->transnoentitiesnoconv('DunningSeeCustomer'));
		}
		$levels = $this->fetchLevels();
		if (is_array($levels) && empty($levels)) {
			return array_merge($reason, array('text' => $langs->transnoentitiesnoconv('DunningReasonNoLevel')));
		}

		return $reason;
	}

	/**
	 * Tell if the reminder job of the core, or one of its clones, is enabled: it would send reminders twice
	 *
	 * @return	bool	True if enabled
	 */
	public function isCoreJobEnabled()
	{
		$sql = "SELECT COUNT(rowid) as nb FROM ".$this->db->prefix()."cronjob";
		$sql .= " WHERE entity IN (0, ".getEntity('cron').") AND objectname = 'Facture' AND methodename = 'sendEmailsRemindersOnInvoiceDueDate'";
		$sql .= " AND status = ".((int) Cronjob::STATUS_ENABLED);
		$resql = $this->db->query($sql);
		if (!$resql) {	// Unknown: the job stops rather than risking reminders sent twice
			$this->error = $this->db->lasterror();
			dol_syslog(__METHOD__.' '.$this->error, LOG_ERR);
			return true;
		}
		$obj = $this->db->fetch_object($resql);

		return ($obj && $obj->nb > 0);
	}

	/**
	 * Send the next reminder level of unpaid customer invoices that are due and reached after the start date.
	 * CAN BE A CRON TASK. The status of this job is the switch of the reminders.
	 *
	 * @param	int		$now	Date of the run, now if 0
	 * @return	int		0 if OK, <>0 if KO (this function is used also by cron so only 0 is OK)
	 */
	public function sendReminders($now = 0)
	{
		global $conf, $langs, $user;

		$now = ($now ?: dol_now());
		$langs->loadLangs(array('bills', 'dunning@dunning'));
		$this->error = '';
		$this->errors = array();
		$this->output = '';
		$this->warnings = array();
		$this->missingfiles = array();
		if ($this->isCoreJobEnabled()) {
			$this->error = ($this->error ?: $langs->trans('DunningCoreJobEnabled', $langs->transnoentitiesnoconv('SendEmailsRemindersOnInvoiceDueDate')));
			return 1;
		}
		if (!$this->canSend($user) || !$user->hasRight('societe', 'client', 'voir')) {	// A run limited to some customers would look complete
			$this->error = $langs->trans('NotEnoughPermissions');
			return 1;
		}
		if (!getDolGlobalInt('DUNNING_START_DATE')) {	// First run: nothing is sent for the past
			if (dolibarr_set_const($this->db, 'DUNNING_START_DATE', (string) $now, 'chaine', 0, '', $conf->entity) < 0) {
				$this->error = $this->db->lasterror();
				return 1;
			}
		}
		$rows = $this->getInvoices($user, $now);
		if (!is_array($rows)) {
			return 1;
		}
		foreach ($rows as $id => $row) {
			if (!$row->due || !$row->auto) {
				unset($rows[$id]);
			}
		}
		$result = ($rows ? $this->send($user, $rows, 0, $now, true) : 0);
		if ($result >= 0 && $this->missingfiles) {	// An email without the PDF of an invoice: an error of the job, seen in the list of the jobs
			$this->errors = array_merge($this->errors, $this->missingfiles);
			$result = count($this->errors);
		}
		$others = array_diff($this->warnings, $this->missingfiles);	// A customer without email: in the output, not an error every day
		$this->output .= ($others ? "\n".implode("\n", $others) : '');
		if ($result > 0) {	// Read by the list of the scheduled jobs
			$this->error = implode("\n", $this->errors);
		}
		dol_syslog(__METHOD__.' '.count($rows).' invoice(s) to remind, '.count($this->errors).' error(s)', LOG_INFO);

		return $result;
	}
}
