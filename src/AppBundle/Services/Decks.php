<?php

namespace AppBundle\Services;

use Doctrine\ORM\EntityManager;
use AppBundle\Entity\Deck;
use AppBundle\Entity\Deckslot;
use Symfony\Bridge\Monolog\Logger;
use AppBundle\Entity\Deckchange;
use AppBundle\Helper\DeckValidationHelper;
use AppBundle\Helper\AgendaHelper;

class Decks
{
	public function __construct(EntityManager $doctrine, DeckValidationHelper $deck_validation_helper, AgendaHelper $agenda_helper, Diff $diff, Logger $logger)
	{
		$this->doctrine = $doctrine;
		$this->deck_validation_helper = $deck_validation_helper;
		$this->agenda_helper = $agenda_helper;
		$this->diff = $diff;
		$this->logger = $logger;
	}

	public function getByUser($user, $decode_variation = FALSE)
	{
		$decks = $user->getDecks();
		$list = [];
		foreach($decks as $deck) {
			$list[] = $deck->jsonSerialize(false);
		}

		return $list;
	}

	public function saveDeck($user, $deck, $decklist_id, $name, $affiliation, $format, $description, $tags, $content, $source_deck)
	{
		$deck_content = [];

		if ($decklist_id) {
			$decklist = $this->doctrine->getRepository('AppBundle:Decklist')->find($decklist_id);
			if ($decklist)
				$deck->setParent($decklist);
		}

		$deck->setName($name);
		$deck->setAffiliation($affiliation);
		$deck->setFormat($format);
		$deck->setDescriptionMd($description);
		$deck->setUser($user);
		$deck->setMinorVersion($deck->getMinorVersion() + 1);
		$cards = [];
		$latestSet = null;
		foreach($content as $card_code => $qtys) {
			$card = $this->doctrine->getRepository('AppBundle:Card')->findOneBy(array(
					"code" => $card_code
			) );
			if(!$card)
				continue;
			$set = $card->getSet();
			if(!$latestSet) {
				$latestSet = $set;
			} else if ($latestSet->getPosition() < $set->getPosition()) {
				$latestSet = $set;
			}
			$cards[$card_code] = $card;

			$eliteness = count(explode('/', (string) $card->getPoints())); $limit = max($card->getDeckLimit() + 1, $eliteness );
			$content[$card_code]['quantity'] = min($content[$card_code]['quantity'], $limit);
			if($card->getType()->getCode() === 'plot') { $content[$card_code]['quantity'] = min($content[$card_code]['quantity'], $eliteness); }
			if($card->getIsUnique() && $card->getType()->getCode() === 'character') { $content[$card_code]['quantity'] = 1; $content[$card_code]['dice'] = min($content[$card_code]['dice'], $eliteness); }
			elseif($card->getHasDie()) { $content[$card_code]['dice'] = min($content[$card_code]['dice'], $limit * $eliteness); }
			elseif(!$card->getHasDie()) { $content[$card_code]['dice'] = 0; }
		}
		$deck->setLastSet($latestSet);
		if(empty($tags)) { $tags = [$affiliation->getCode()]; }
		if(is_string($tags)) 
		{
			$tags = preg_split('/\s+/', $tags);
		}
		$tags = implode(' ', array_unique(array_values($tags)));
		$deck->setTags($tags);
		$this->doctrine->persist($deck);

		// on the deck content
		if ($source_deck) {
			list($listings) = $this->diff->diffContents(array(
				$content,
				$source_deck->getSlots()->getContent()
			));
			$changes = $this->getUnsavedChanges($deck);
			foreach($changes as $change) {
				$this->doctrine->remove($change);
			}
			$this->doctrine->flush();
			if (count($listings[0]) || count($listings[1])) {
				$change = new Deckchange();
				$change->setDeck($deck);
				$change->setVariation(json_encode($listings));
				$change->setIsSaved(TRUE);
				$change->setVersion($deck->getVersion());
				$this->doctrine->persist($change);
				$this->doctrine->flush();
			}

			$deck->setMajorVersion($source_deck->getMajorVersion());
			$deck->setMinorVersion($source_deck->getMinorVersion());
		}

		foreach ($deck->getSlots() as $slot) {
			$deck->removeSlot($slot);
			$this->doctrine->remove($slot);
		}

		foreach ($content as $card_code => $qtys) {
			$qty = $qtys['quantity'] ?? 0;
			$dice = $qtys['dice'] ?? 0;
			$card = $cards[$card_code];
			$slot = new Deckslot();
			$slot->setQuantity($qty);
			$slot->setDice($dice);
			$slot->setCard($card);
			$slot->setDeck($deck);
			$deck->addSlot($slot);
			$deck_content[$card_code] = array (
				'card' => $card,
				'qty' => $qty,
				'dice' => $dice
			);
		}

		$deck->setProblem($this->deck_validation_helper->findProblem($deck));

		return $deck->getId();
	}

	public function revertDeck($deck)
	{
		$changes = $this->getUnsavedChanges ( $deck );
		foreach ( $changes as $change ) {
			$this->doctrine->remove ( $change );
		}
		if(count($deck->getSlots()) === 0 || (
			count($deck->getSlots()) === 1 && $deck->getSlots()->getAgenda()
		) ) {
			$this->doctrine->remove($deck);
		}
		$this->doctrine->flush ();
	}

	public function getUnsavedChanges($deck)
	{
		return $this->doctrine->getRepository ( 'AppBundle:Deckchange' )->findBy ( array (
				'deck' => $deck,
				'isSaved' => FALSE
		) );
	}
}
