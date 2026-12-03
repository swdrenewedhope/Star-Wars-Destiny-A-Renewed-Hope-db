<?php

namespace AppBundle\Services;

use AppBundle\Entity\User;
use Doctrine\ORM\EntityManager;
use FOS\UserBundle\Model\UserManagerInterface;

class Accounts
{
    const GRAVEYARD_USERNAME = 'deleted-user';

    public function __construct(EntityManager $doctrine, UserManagerInterface $userManager)
    {
        $this->doctrine = $doctrine;
        $this->userManager = $userManager;
    }

    public function delete(User $user)
    {
        $graveyard = $this->graveyard();
        $connection = $this->doctrine->getConnection();
        $connection->beginTransaction();

        try {
            $params = ['user' => $user->getId(), 'graveyard' => $graveyard->getId()];

            $connection->executeUpdate('UPDATE decklist SET parent_deck_id = NULL WHERE parent_deck_id IN (SELECT id FROM deck WHERE user_id = :user)', $params);
            foreach ($user->getDecks() as $deck) {
                $this->doctrine->remove($deck);
            }
            if ($user->getCollection()) {
                $this->doctrine->remove($user->getCollection());
            }
            $this->doctrine->flush();

            foreach (['decklist', 'comment', 'review', 'reviewcomment'] as $table) {
                $connection->executeUpdate("UPDATE $table SET user_id = :graveyard WHERE user_id = :user", $params);
            }
            $connection->executeUpdate('UPDATE decklist d JOIN vote v ON v.decklist_id = d.id SET d.nb_votes = GREATEST(d.nb_votes - 1, 0) WHERE v.user_id = :user', $params);
            $connection->executeUpdate('UPDATE decklist d JOIN favorite f ON f.decklist_id = d.id SET d.nb_favorites = GREATEST(d.nb_favorites - 1, 0) WHERE f.user_id = :user', $params);
            $connection->executeUpdate('UPDATE review r JOIN reviewvote rv ON rv.review_id = r.id SET r.nb_votes = GREATEST(r.nb_votes - 1, 0) WHERE rv.user_id = :user', $params);
            foreach (['vote', 'favorite', 'reviewvote', 'oauth2_access_token', 'oauth2_refresh_token', 'oauth2_auth_code'] as $table) {
                $connection->executeUpdate("DELETE FROM $table WHERE user_id = :user", $params);
            }
            $connection->executeUpdate('DELETE FROM follow WHERE following_id = :user OR follower_id = :user', $params);
            $connection->executeUpdate('DELETE FROM user WHERE id = :user', $params);

            $connection->commit();
        } catch (\Exception $e) {
            $connection->rollBack();
            throw $e;
        }

        $this->doctrine->detach($user);
    }

    private function graveyard()
    {
        $graveyard = $this->userManager->findUserByUsername(self::GRAVEYARD_USERNAME);
        if ($graveyard) {
            return $graveyard;
        }

        $graveyard = $this->userManager->createUser();
        $graveyard->setUsername(self::GRAVEYARD_USERNAME);
        $graveyard->setEmail(self::GRAVEYARD_USERNAME.'@deleted.invalid');
        $graveyard->setPlainPassword(bin2hex(random_bytes(32)));
        $graveyard->setEnabled(false);
        $this->userManager->updateUser($graveyard);

        return $graveyard;
    }
}
